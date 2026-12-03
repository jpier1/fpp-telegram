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

    if ($action === 'start') {
        if ($playlist !== '') {
            @file_put_contents($_nameFile, $playlist);
        }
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

        // Lead-In fires on the first item of the LeadIn section only.
        if ($section === 'LeadIn' && $item === 0 && $cfg['notify_lead_in'] === '1') {
            $msg = telegramApplyVars($cfg['msg_lead_in'], ['playlist' => $playlist]);
            telegramSend($cfg, $msg, 'lead_in', true);
        }

        // Lead-Out fires on the first item of the LeadOut section only.
        if ($section === 'LeadOut' && $item === 0 && $cfg['notify_lead_out'] === '1') {
            $msg = telegramApplyVars($cfg['msg_lead_out'], ['playlist' => $playlist]);
            telegramSend($cfg, $msg, 'lead_out', true);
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
    if (($action === '' || $action === 'start') && $cfg['notify_sequence_start'] === '1') {
        $msg = telegramApplyVars($cfg['msg_sequence_start'], [
            'sequence' => $sequence,
            'title'    => $title,
            'artist'   => $artist,
            'album'    => $album,
            'length'   => $length,
        ]);
        telegramSend($cfg, $msg, 'sequence_start', true);
    }

}

exit(0);
