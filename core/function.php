<?php


# MANTIS METHODS FROM bug_monitor_add.php
function imatic_add_monitoring($f_usernames, $bug_id)
{
    if (is_blank($f_usernames)) {
        return;
    }

    $t_usernames = preg_split('/[,|]/', $f_usernames, -1, PREG_SPLIT_NO_EMPTY);

    $t_user_ids = array();
    foreach ($t_usernames as $t_username) {
        $t_user_ids[] = user_get_id_by_name(trim($t_username));
    }

    imatic_add_monitoring_users($t_user_ids, $bug_id);
}

/**
 * Add monitoring for the given user ids.
 *
 * Each user is added separately and failures are swallowed: MonitorAddCommand
 * throws when the target user has no access to the project or when the acting
 * user may not add monitors for others. Automonitoring is a convenience, it
 * must never abort the bug update that triggered it.
 *
 * @param array $p_user_ids
 * @param int   $p_bug_id
 * @return void
 */
function imatic_add_monitoring_users(array $p_user_ids, $p_bug_id)
{
    if (!$p_bug_id) {
        return;
    }

    $t_user_ids = array_unique(array_filter(array_map('intval', $p_user_ids)));

    foreach ($t_user_ids as $t_user_id) {
        if (!user_exists($t_user_id)) {
            continue;
        }

        if (imatic_is_excluded_from_monitoring($t_user_id)) {
            continue;
        }

        $t_data = array(
            'query' => array('issue_id' => $p_bug_id),
            'payload' => array('users' => array(array('id' => $t_user_id))),
        );

        try {
            $t_command = new MonitorAddCommand($t_data);
            $t_command->execute();
        } catch (Exception $e) {
            continue;
        }
    }
}

/**
 * Whether the user is excluded from automonitoring.
 *
 * Service accounts such as the EmailReporting user report issues and add notes
 * without being members of the project, so monitoring them is both pointless
 * and rejected by MonitorAddCommand. Configure them once instead of granting
 * the account access to every project.
 *
 * Accepts user ids and user names, so the option can be filled in from the
 * Configuration Report screen with whatever is at hand.
 *
 * @param int $p_user_id
 * @return bool
 */
function imatic_is_excluded_from_monitoring($p_user_id)
{
    static $s_excluded_ids = null;

    if ($s_excluded_ids === null) {
        $s_excluded_ids = array();

        foreach ((array)plugin_config_get('automonitoring_excluded_users') as $t_excluded) {
            if (is_numeric($t_excluded)) {
                $s_excluded_ids[] = (int)$t_excluded;
                continue;
            }

            $t_excluded_id = user_get_id_by_name(trim($t_excluded));
            if ($t_excluded_id) {
                $s_excluded_ids[] = (int)$t_excluded_id;
            }
        }
    }

    return in_array((int)$p_user_id, $s_excluded_ids, true);
}

/**
 * Keep only the mentioned users who can see the given note.
 *
 * Same check core uses to decide who gets the mention e-mail: view_bug_threshold
 * on the issue, raised to private_bugnote_threshold for a private note.
 *
 * @param array $p_user_ids
 * @param int   $p_bugnote_id
 * @return array user ids with access
 */
function imatic_mention_filter_users_with_access(array $p_user_ids, $p_bugnote_id)
{
    if (empty($p_user_ids)) {
        return array();
    }

    return access_has_bugnote_level_filter(
        config_get('view_bug_threshold'),
        $p_bugnote_id,
        $p_user_ids
    );
}

/**
 * Whether a mentioned user who cannot see the issue would see it as a monitor.
 *
 * That is the case of a user with a limited view ($g_limit_view_unless_threshold:
 * only the issues he reported, handles or monitors): his role is good enough for
 * the issue (and for the private note), the one thing missing is the monitoring.
 * A mention then puts him on the monitor list, which is what opens the issue.
 *
 * The acting user must be allowed to add other people as monitors, so a mention
 * never gives more than the "add monitor" form of the issue page would.
 *
 * Call it only for users for whom access_has_bug_level() failed.
 *
 * @param int  $p_bug_id
 * @param int  $p_user_id      The mentioned user.
 * @param bool $p_private_note Whether the mention is in a private note.
 * @return bool
 */
function imatic_mention_monitoring_gives_access($p_bug_id, $p_user_id, $p_private_note = false)
{
    if (!plugin_config_get('mention_monitors_limited_users')
        || !plugin_config_get('automonitoring_when_mentioned')) {
        return false;
    }

    $p_user_id = (int)$p_user_id;

    if (!user_exists($p_user_id) || !user_is_enabled($p_user_id) || user_is_anonymous($p_user_id)
        || imatic_is_excluded_from_monitoring($p_user_id)) {
        return false;
    }

    $t_project_id = bug_get_field($p_bug_id, 'project_id');

    # Without the limited view the user is kept out by something monitoring does not change.
    if (!access_has_limited_view($t_project_id, $p_user_id)) {
        return false;
    }

    $t_level = access_get_project_level($t_project_id, $p_user_id);

    $t_thresholds = array(
        config_get('view_bug_threshold', null, $p_user_id, $t_project_id),
        # MonitorAddCommand refuses a monitor below this level
        config_get('monitor_bug_threshold', null, null, $t_project_id),
    );

    if (bug_get_field($p_bug_id, 'view_state') == VS_PRIVATE && !bug_is_user_reporter($p_bug_id, $p_user_id)) {
        $t_thresholds[] = config_get('private_bug_threshold', null, $p_user_id, $t_project_id);
    }

    if ($p_private_note) {
        $t_thresholds[] = config_get('private_bugnote_threshold', null, $p_user_id, $t_project_id);
    }

    foreach ($t_thresholds as $t_threshold) {
        if (!access_compare_level($t_level, $t_threshold)) {
            return false;
        }
    }

    # ... and the author may add other people as monitors
    return access_has_bug_level(
        config_get('monitor_add_others_bug_threshold', null, null, $t_project_id),
        $p_bug_id
    );
}

/**
 * Of the given users, those who cannot see the issue now but will as monitors.
 *
 * @param int   $p_bug_id
 * @param array $p_user_ids     Users without access to the issue (or the private note).
 * @param bool  $p_private_note
 * @return int[]
 */
function imatic_mention_filter_users_gaining_access($p_bug_id, array $p_user_ids, $p_private_note = false)
{
    $t_user_ids = array();

    foreach (array_unique(array_map('intval', $p_user_ids)) as $t_user_id) {
        if (imatic_mention_monitoring_gives_access($p_bug_id, $t_user_id, $p_private_note)) {
            $t_user_ids[] = $t_user_id;
        }
    }

    return $t_user_ids;
}

/**
 * Put the users with a limited view on the monitor list and return those who
 * really got there (and so can see the issue from now on).
 *
 * @param int   $p_bug_id
 * @param array $p_user_ids As returned by imatic_mention_filter_users_gaining_access().
 * @return int[]
 */
function imatic_mention_monitor_limited_users($p_bug_id, array $p_user_ids)
{
    if (empty($p_user_ids)) {
        return array();
    }

    imatic_add_monitoring_users($p_user_ids, $p_bug_id);

    $t_added = array();
    foreach ($p_user_ids as $t_user_id) {
        if (user_is_monitoring_bug($t_user_id, $p_bug_id)) {
            $t_added[] = (int)$t_user_id;
        }
    }

    return $t_added;
}

/**
 * Check the @mentions in a note that is still being written.
 *
 * The note does not exist yet, so the private-note rule of
 * access_has_bugnote_level() is replicated here: for a private note the
 * threshold is raised to private_bugnote_threshold of the issue's project.
 *
 * @param int    $p_bug_id
 * @param string $p_text    Note text as typed so far.
 * @param bool   $p_private Whether the note will be private.
 * @param string $p_pending The mention the caret is in, without the tag ("zac" while
 *                          "@zac" is being typed), or '' when the caret is in none.
 *                          It is left out until it is finished: a separator after it,
 *                          a pick from the completion or the caret somewhere else.
 * @return array ['no_access' => [username, ...], 'will_monitor' => [username, ...],
 *                'unknown' => [candidate, ...]]; will_monitor are the users who do
 *                not see the issue yet but will once the mention makes them monitors
 */
function imatic_mention_check_access($p_bug_id, $p_text, $p_private, $p_pending = '')
{
    $t_result = array('no_access' => array(), 'will_monitor' => array(), 'unknown' => array());

    if (!mention_enabled() || is_blank($p_text)) {
        return $t_result;
    }

    # "@param", "@media" and the like inside code are not mentions worth a warning.
    $p_text = imatic_mention_strip_code($p_text);

    $t_candidates = imatic_mention_get_candidates($p_text);
    if (empty($t_candidates)) {
        return $t_result;
    }

    $t_users = imatic_mention_get_users($p_text); # username => id
    $t_project_id = bug_get_field($p_bug_id, 'project_id');
    $t_view_threshold = config_get('view_bug_threshold', null, null, $t_project_id);

    # A period or a dash may end the mention as well as continue the user name
    # ("@jan." on the way to "@jan.pekar"): then it counts once it names a user.
    $t_pending = rtrim((string)$p_pending, '.-@');
    $t_pending_open = $t_pending !== '' && $t_pending === (string)$p_pending;
    if ($t_pending !== '' && count(array_keys(imatic_mention_get_candidate_matches($p_text), $t_pending)) > 1) {
        # mentioned elsewhere in the text too, and that one is finished
        $t_pending = '';
    }

    foreach ($t_candidates as $t_candidate) {
        if ($t_pending !== '' && (string)$t_candidate === $t_pending
            && ($t_pending_open || !isset($t_users[$t_candidate]))) {
            continue;
        }

        if (!isset($t_users[$t_candidate])) {
            # The candidate regex only knows ASCII word characters, so it cuts
            # "@všem" down to "v". Do not report such fragments as typos.
            if (!preg_match('/' . preg_quote(mentions_tag() . $t_candidate, '/') . '\p{L}/u', $p_text)) {
                $t_result['unknown'][] = $t_candidate;
            }
            continue;
        }

        $t_user_id = (int)$t_users[$t_candidate];
        $t_threshold = $t_view_threshold;

        if ($p_private) {
            $t_private_threshold = config_get('private_bugnote_threshold', null, $t_user_id, $t_project_id);
            $t_threshold = max($t_threshold, $t_private_threshold);
        }

        if (access_has_bug_level($t_threshold, $p_bug_id, $t_user_id)) {
            continue;
        }

        if (imatic_mention_monitoring_gives_access($p_bug_id, $t_user_id, $p_private)) {
            $t_result['will_monitor'][] = $t_candidate;
        } else {
            $t_result['no_access'][] = $t_candidate;
        }
    }

    return $t_result;
}

/**
 * Remove Markdown code from a note: fenced blocks (``` or ~~~, an unclosed one
 * runs to the end because the note is still being typed) and inline `code`.
 *
 * Only used for the while-typing warning; the monitors added on save follow
 * core's mention processing, which does not know about code.
 *
 * @param string $p_text
 * @return string
 */
function imatic_mention_strip_code($p_text)
{
    $t_text = preg_replace('/^[ \t]*(`{3,}|~{3,})[^\n]*\n.*?(?:^[ \t]*\1[ \t]*$|\z)/ms', ' ', $p_text);
    # Inline code: a backtick run closed by a run of the same length (may span lines).
    $t_text = preg_replace('/(`+)(?!`)[\s\S]*?(?<!`)\1(?!`)/', ' ', $t_text);

    return $t_text === null ? $p_text : $t_text;
}

/**
 * Ids of the users mentioned in the texts of the issue itself: summary,
 * description, steps to reproduce and additional information.
 *
 * @param BugData $p_bug
 * @return int[]
 */
function imatic_bug_mentioned_user_ids(BugData $p_bug)
{
    $t_user_ids = array();

    $t_texts = array(
        $p_bug->summary,
        $p_bug->description,
        $p_bug->steps_to_reproduce,
        $p_bug->additional_information,
    );

    foreach ($t_texts as $t_text) {
        foreach (imatic_mention_get_users((string)$t_text) as $t_user_id) {
            $t_user_ids[] = (int)$t_user_id;
        }
    }

    return array_values(array_unique($t_user_ids));
}

/**
 * The issue texts as the body of the mention mail, laid out the way
 * BugData::process_mentions() does it for a new issue.
 *
 * @param BugData $p_bug
 * @return string
 */
function imatic_bug_mention_text(BugData $p_bug)
{
    $t_text = $p_bug->description . "\n\n";

    if (!is_blank($p_bug->steps_to_reproduce)) {
        $t_text .= lang_get('email_steps_to_reproduce') . "\n\n";
        $t_text .= $p_bug->steps_to_reproduce . "\n\n";
    }

    if (!is_blank($p_bug->additional_information)) {
        $t_text .= lang_get('email_additional_information') . "\n\n";
        $t_text .= $p_bug->additional_information . "\n\n";
    }

    return $t_text;
}

/**
 * Given a string find the @ mentioned users.  The return list is a valid
 * list of valid mentioned users.  The list will be empty if the mentions
 * feature is disabled.
 *
 * @param string $p_text The text to process.
 * @return array with valid usernames as keys and their ids as values.
 */
function imatic_mention_get_users( $p_text ) {
    if ( !mention_enabled() ) {
        return array();
    }

    $t_matches = imatic_mention_get_candidates( $p_text );
    if( empty( $t_matches )) {
        return array();
    }

    $t_mentioned_users = array();

    foreach( $t_matches as $t_candidate ) {
        if( $t_user_id = user_get_id_by_name( $t_candidate ) ) {
            if( false === $t_user_id ) {
                continue;
            }

            $t_mentioned_users[$t_candidate] = $t_user_id;
        }
    }

    return $t_mentioned_users;
}

/**
 * Imatic update: this also get user name which is an email adress
 * A method that takes in a text argument and extracts all candidate @ mentions
 * from it.  The return list will not include the @ sign and will not include
 * duplicates.  This method is mainly for testability and it doesn't take into
 * consideration whether the @ mentions features is enabled or not.
 *
 * @param string $p_text The text to process.
 * @return array of @ mentions without the @ sign.
 * @private
 */
function imatic_mention_get_candidates( $p_text ) {
    return array_unique( imatic_mention_get_candidate_matches( $p_text ) );
}

/**
 * Every candidate @ mention of the text in the order of appearance, the repeated
 * ones included. See imatic_mention_get_candidates().
 *
 * @param string $p_text The text to process.
 * @return array of @ mentions without the @ sign.
 * @private
 */
function imatic_mention_get_candidate_matches( $p_text ) {
    if( is_blank( $p_text ) ) {
        return array();
    }

    static $s_pattern = null;
    if( $s_pattern === null ) {
        $t_quoted_tag = preg_quote( mentions_tag() );
        $s_pattern = '/(?:'
            # Negative lookbehind to ensure we have whitespace or start of
            # string before the tag - ensures we don't match a tag in the
            # middle of a word (e.g. e-mail address)
            . '(?<=^|[^\w@.])'
            # Negative lookbehind to ensure we don't match multiple tags
            . '(?<!' . $t_quoted_tag . ')' . $t_quoted_tag
            . ')'
            # any word char, dash or period, must end with word char
            . '([\w\-.@]*[\w])'
            # Lookforward to ensure next char is not a valid mention char or
            # the end of the string, or the mention tag
            . '(?=[^\w@]|$)'
            . '(?!$t_quoted_tag)'
            . '/';
    }
//    pre_r($s_pattern);

    preg_match_all( $s_pattern, $p_text, $t_mentions );

    return $t_mentions[1];
}