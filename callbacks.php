#!/usr/bin/php
<?php
/**
 * fpp-telegram/callbacks.php
 *
 * FPP calls this file automatically for playlist and media events.
 * Invoked by FPP's /scripts/eventScript wrapper as:
 *
 *   callbacks.php --list
 *     → print which event types this plugin handles, one per line
 *
 *   callbacks.php --type playlist --data '<JSON>'
 *     → playlist event fired (start, stop, etc.)
 *
 *   callbacks.php --type media --data '<JSON>'
 *     → media/sequence event fired (start, stop)
 *
 * FPP blocks until this script exits, so we do our work and exit quickly.
 */

require_once(dirname(__FILE__) . "/scripts/telegramFunctions.php");

//-----------------------------------------------------------------------------
// Parse command-line arguments
$type = '';
$data = '';

for ($i = 1; $i < $argc; $i++) {
    if ($argv[$i] === '--list') {
        // FPP parses this as a comma-separated list (not newline-separated)
        echo "playlist,media";
        exit(0);
    }
    if ($argv[$i] === '--type' && isset($argv[$i + 1])) {
        $type = $argv[$i + 1];
        $i++;
        continue;
    }
    if ($argv[$i] === '--data' && isset($argv[$i + 1])) {
        $data = $argv[$i + 1];
        $i++;
        continue;
    }
}

if ($type === '' || $data === '') {
    exit(0); // Nothing to do
}

// Log the callback with action and name for easier troubleshooting
$_action = '';
$_name   = '';
$_rawPayload = json_decode($data, true);
if (is_array($_rawPayload)) {
    $_action = strtolower($_rawPayload['Action'] ?? $_rawPayload['action'] ?? '');
    $_name   = $type === 'playlist'
        ? ($_rawPayload['Playlist'] ?? $_rawPayload['playlist'] ?? $_rawPayload['name'] ?? '')
        : basename($_rawPayload['Sequence'] ?? $_rawPayload['Filename'] ?? $_rawPayload['filename'] ?? '');
}
// Suppress high-frequency informational callbacks we never act on (fires every sequence transition)
$_highFreq = ($type === 'playlist' && in_array($_action, ['playing', 'query_next']));
if (!$_highFreq) {
    telegramLog("Callback received: type={$type} action={$_action}" . ($_name ? " name={$_name}" : ''));
}

//-----------------------------------------------------------------------------
$cfg     = loadTelegramConfig();

if ($cfg['debug_logging'] === '1') {
    telegramLog("Callback payload: " . $data);
}

$payload = $_rawPayload;
if (!is_array($payload)) {
    exit(0);
}

// Master notifications gate
if ($cfg['notifications_enabled'] !== '1') {
    telegramLog("Callback suppressed [type={$type}] — notifications disabled", 'INFO');
    exit(0);
}

//-----------------------------------------------------------------------------
// PLAYLIST events
// FPP passes: Action (start|stop|playing|query_next), Playlist name, etc.
if ($type === 'playlist') {
    $action   = strtolower($payload['Action']   ?? $payload['action']   ?? '');
    $playlist = $payload['Playlist'] ?? $payload['playlist'] ?? $payload['name'] ?? '';

    // FPP clears the playlist name in the stop payload, so we persist it from start.
    $_nameFile = '/tmp/fpp-telegram-playlist-name';

    // Flag files prevent lead-in/lead-out from firing more than once per playlist run.
    $_leadInFlag  = '/tmp/fpp-telegram-leadin-sent';
    $_leadOutFlag = '/tmp/fpp-telegram-leadout-sent';

    if ($action === 'start') {
        if ($playlist !== '') {
            @file_put_contents($_nameFile, $playlist);
        }
        @unlink($_leadInFlag);
        @unlink($_leadOutFlag);
        if ($cfg['notify_playlist_start'] === '1') {
            $msg = telegramApplyVars($cfg['msg_playlist_start'], ['playlist' => $playlist]);
            telegramSend($cfg, $msg, 'playlist_start', true);
        }
    }

    // Keep the name file current during playback so a stop after an RF playlist
    // swap still has the correct name even if no new start callback fired.
    if ($action === 'playing' && $playlist !== '') {
        @file_put_contents($_nameFile, $playlist);
    }

    if ($action === 'playing') {
        $section = $payload['Section'] ?? $payload['section'] ?? '';
        $item    = (int)($payload['Item'] ?? $payload['item'] ?? -1);

        // Lead-In fires once when the LeadIn section first becomes active.
        // Item 0 is often an FPP command with no 'playing' callback, so we
        // fire on the first 'playing' event in the section and use a flag
        // file to prevent duplicate sends within the same playlist run.
        if ($section === 'LeadIn' && $cfg['notify_lead_in'] === '1') {
            if (!file_exists($_leadInFlag)) {
                @touch($_leadInFlag);
                $msg = telegramApplyVars($cfg['msg_lead_in'], ['playlist' => $playlist]);
                telegramSend($cfg, $msg, 'lead_in', true);
            }
        }

        // Lead-Out fires once when the LeadOut section first becomes active.
        if ($section === 'LeadOut' && $cfg['notify_lead_out'] === '1') {
            if (!file_exists($_leadOutFlag)) {
                @touch($_leadOutFlag);
                $msg = telegramApplyVars($cfg['msg_lead_out'], ['playlist' => $playlist]);
                telegramSend($cfg, $msg, 'lead_out', true);
            }
        }
    }

    if ($action === 'stop' || $action === 'stopping') {
        if ($playlist === '') {
            $playlist = @file_get_contents($_nameFile) ?: 'Unknown';
        }
        @unlink($_nameFile);
        if ($cfg['notify_playlist_end'] === '1') {
            $msg = telegramApplyVars($cfg['msg_playlist_end'], ['playlist' => $playlist]);
            telegramSend($cfg, $msg, 'playlist_end', true);
        }
    }
}

//-----------------------------------------------------------------------------
// RF viewer request check
// Called from the media callback when a sequence starts.
// Scans the last 30 seconds of the RF log for a viewer request matching
// the sequence that just began. The 30-second window covers the typical
// 4-8 second gap between the RF log entry and the FPP media callback.
function rfGetViewerRequest($sequence) {
    if (!rfIsAvailable()) {
        return null;
    }

    $logFile   = RF_LOG_FILE;
    $threshold = time() - 30;

    // Read the tail of the RF log — viewer requests are small entries
    // so the last 32 KB is more than enough for a 30-second window.
    $handle = @fopen($logFile, 'r');
    if (!$handle) {
        return null;
    }
    // fseek to 32 KB before EOF; fall back to start of file if log is smaller.
    if (@fseek($handle, -32768, SEEK_END) !== 0) {
        @fseek($handle, 0);
    }
    $tail = @fread($handle, 32768);
    @fclose($handle);

    if ($tail === false || $tail === '') {
        return null;
    }

    // Each RF log line: [YYYY-MM-DD HH:MM:SS] ... Queuing requested sequence TITLE at index N
    $bestTime  = 0;
    $bestTitle = null;

    foreach (explode("\n", $tail) as $line) {
        if (strpos($line, 'Queuing requested sequence') === false) {
            continue;
        }
        // Extract timestamp
        // RF log format: "2026-12-03 02:19:49 PM: ..."
        if (!preg_match('/^(\d{4}-\d{2}-\d{2} \d{1,2}:\d{2}:\d{2} [AP]M):/', $line, $tm)) {
            continue;
        }
        $lineTime = strtotime($tm[1]);
        if ($lineTime < $threshold) {
            continue;
        }
        // Extract song title: "Queuing requested sequence TITLE at index N"
        if (!preg_match('/Queuing requested sequence (.+?) at index \d+/i', $line, $m)) {
            continue;
        }
        $title = trim($m[1]);
        // Prefer the most recent matching entry within the window
        if ($lineTime >= $bestTime) {
            $bestTime  = $lineTime;
            $bestTitle = $title;
        }
    }

    if ($bestTitle === null) {
        return null;
    }
    // Only return if the RF-queued title matches the sequence now playing.
    // A stale RF entry from the previous song must not fire for the next one.
    $seqBase = pathinfo($sequence, PATHINFO_FILENAME);
    if (strcasecmp($bestTitle, $seqBase) !== 0) {
        return null;
    }
    return $bestTitle;
}

//-----------------------------------------------------------------------------
// MEDIA / SEQUENCE events
// FPP passes: Action (start|stop), Filename, etc.
if ($type === 'media') {
    $action   = strtolower($payload['Action']   ?? $payload['action']   ?? '');
    $sequence = basename($payload['Sequence'] ?? $payload['Filename'] ?? $payload['filename'] ?? 'Unknown');

    // Extract ID3 tag fields. Title falls back to filename when the tag is absent
    // so templates using %TITLE% always get a readable value.
    $title  = trim($payload['title']   ?? $payload['Title']   ?? '');
    $artist = trim($payload['artist']  ?? $payload['Artist']  ?? '');
    $album  = trim($payload['album']   ?? $payload['Album']   ?? '');
    $mins   = (int)($payload['minutes'] ?? $payload['Minutes'] ?? 0);
    $secs   = (int)($payload['seconds'] ?? $payload['Seconds'] ?? 0);
    $length = sprintf('%d:%02d', $mins, $secs);
    if ($title === '') {
        $title = $sequence;
    }

    // FPP 9.x fires the media callback on sequence start with no Action field.
    // Also handle an explicit 'start' action for older FPP versions.
    if ($action === '' || $action === 'start') {
        if ($cfg['notify_sequence_start'] === '1') {
            $msg = telegramApplyVars($cfg['msg_sequence_start'], [
                'sequence' => $sequence,
                'title'    => $title,
                'artist'   => $artist,
                'album'    => $album,
                'length'   => $length,
            ]);
            telegramSend($cfg, $msg, 'sequence_start', true);
        }

        if ($cfg['notify_rf_request'] === '1') {
            $rfTitle = rfGetViewerRequest($sequence);
            if ($rfTitle !== null && $cfg['rf_psa_patterns'] !== '') {
                // Suppress notifications for RF-managed PSAs. The RF log uses
                // the same format for PSAs and viewer requests, so we filter
                // by user-configured keywords (e.g. "Bumper").
                foreach (array_filter(array_map('trim', explode(',', $cfg['rf_psa_patterns']))) as $pat) {
                    if ($pat !== '' && stripos($rfTitle, $pat) !== false) {
                        $rfTitle = null;
                        break;
                    }
                }
            }
            if ($rfTitle !== null) {
                // FPP sometimes fires the media callback twice for the same
                // sequence. Skip if we already sent rf_request for it recently.
                $_rfSentFile = '/tmp/fpp-telegram-rf-last-sent';
                $_rfSent     = @file_get_contents($_rfSentFile);
                list($_rfLastSeq, $_rfLastTime) = $_rfSent ? explode('|', $_rfSent, 2) : ['', 0];
                if ($sequence !== $_rfLastSeq || time() - (int)$_rfLastTime > 60) {
                    @file_put_contents($_rfSentFile, $sequence . '|' . time());
                    $rfArtist = $artist;
                    $msg = telegramApplyVars($cfg['msg_rf_request'], [
                        'title'  => $rfTitle,
                        'artist' => $rfArtist,
                    ]);
                    telegramSend($cfg, $msg, 'rf_request', true);
                }
            }
        }
    }

}

exit(0);
