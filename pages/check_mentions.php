<?php
/**
 * JSON endpoint: which @mentions in the note being written point to users
 * who cannot see the issue (or the private note), and which point to no user.
 *
 * POST body (JSON): { "bug_id": int, "text": string, "private": bool, "pending": string }
 *                   pending: the mention the caret is in (without the tag), not checked yet
 * Response:         { "no_access": [username, ...], "will_monitor": [username, ...],
 *                     "unknown": [candidate, ...] }
 *                   will_monitor: users with a limited view who will see the issue
 *                   once the mention makes them monitors
 */

require_api('authentication_api.php');
require_api('access_api.php');
require_api('bug_api.php');
require_api('config_api.php');

header('Content-Type: application/json');

auth_ensure_user_authenticated();

if (!plugin_config_get('mention_access_warning')) {
    http_response_code(404);
    echo json_encode(['error' => 'Mention access warning is disabled']);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    echo json_encode(['error' => 'Only POST requests are allowed']);
    exit;
}

$t_data = json_decode(file_get_contents('php://input'), true);
$t_bug_id = isset($t_data['bug_id']) ? (int)$t_data['bug_id'] : 0;
$t_text = isset($t_data['text']) && is_string($t_data['text']) ? $t_data['text'] : '';
$t_private = !empty($t_data['private']);
$t_pending = isset($t_data['pending']) && is_string($t_data['pending']) ? substr($t_data['pending'], 0, 255) : '';

# A note cannot be longer than this, and every @candidate costs a user lookup.
$t_max_length = (int)config_get('max_textarea_length');
if ($t_max_length > 0) {
    $t_text = function_exists('mb_substr') ? mb_substr($t_text, 0, $t_max_length) : substr($t_text, 0, $t_max_length);
}

if ($t_bug_id <= 0 || !bug_exists($t_bug_id)) {
    http_response_code(400);
    echo json_encode(['error' => 'Invalid bug_id']);
    exit;
}

# The warning belongs to the note form, so it answers only those who may use
# that form: somebody who can see the issue and add a note to it. A read-only
# account has no business asking who else can see the issue.
access_ensure_bug_level(config_get('view_bug_threshold'), $t_bug_id);
access_ensure_bug_level(config_get('add_bugnote_threshold'), $t_bug_id);

# Who can read private notes is told only to those who can read them too.
if ($t_private && !access_has_bug_level(config_get('private_bugnote_threshold'), $t_bug_id)) {
    $t_private = false;
}

echo json_encode(imatic_mention_check_access($t_bug_id, $t_text, $t_private, $t_pending));
