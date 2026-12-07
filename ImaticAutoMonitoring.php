<?php

require 'core/function.php';

class ImaticAutoMonitoringPlugin extends MantisPlugin
{
    private const MOVE_ACTION = 'MOVE';

    public function register()
    {
        $this->name = 'Imatic automonitoring';
        $this->description = 'Auto monitoring when someone is @mentioned or assigned or changed status; warns when a mentioned user cannot see the issue';
        $this->version = '0.5.0';
        $this->requires = [
            'MantisCore' => '2.0.0',
        ];

        $this->author = 'Imatic Software s.r.o.';
        $this->contact = 'info@imatic.cz';
        $this->url = 'https://www.imatic.cz/';
    }

    public function config(): array
    {
        return [
            # Covers notes and the texts of the issue itself (summary, description,
            # steps to reproduce, additional information), on report and on update.
            'automonitoring_when_mentioned' => true,
            # The core mails mentioned users for a new issue and a new note but not
            # for an update of the issue texts. With this on, a user whose mention
            # was added by an update gets the same "you were mentioned" mail.
            'mention_notification_when_updated' => true,
            # Show a warning under the note textarea while typing when an
            # @mentioned user cannot see the issue (or the private note).
            'mention_access_warning' => true,
            # A mentioned user with a limited view (limit_view_unless_threshold:
            # only the issues he reported, handles or monitors) who does not see
            # the issue yet becomes a monitor, which gives him access, and gets
            # the mention mail. Only when the author may add monitors
            # (monitor_add_others_bug_threshold). Off: such a user is skipped.
            'mention_monitors_limited_users' => true,
            'automonitoring_when_commented' => true,
            'automonitoring_when_assigned' => true,
            'automonitoring_when_unassigned' => true,
            'automonitoring_when_created' => true,
            'automonitoring_when_change_status' => true,
            'atomonitoring_when_move_to_another_project' => true,
            # Service accounts (EmailReporting user, importers) that must never
            # be put on a monitor list. User ids or user names.
            'automonitoring_excluded_users' => [],
            'self_automonitoring_when_change_status' => true,
            'self_automonitoring_when_assigned' => [
                'allow' => true,
                'access_level' => 90
            ]
        ];
    }

    public function hooks(): array
    {
        return [
            'EVENT_UPDATE_BUG' => 'event_update_bug_hook',
            'EVENT_BUGNOTE_ADD' => 'event_bugnote_add_hook',
            'EVENT_BUG_ACTION' => 'event_bug_action_hook',
            'EVENT_REPORT_BUG' => 'event_bug_add_hook',
            'EVENT_BUGNOTE_ADD_FORM' => 'event_bugnote_add_form',
        ];
    }

    /**
     * Render the (hidden) warning row and load the script that checks the
     * @mentions in the note being written against the users' access.
     */
    public function event_bugnote_add_form($p_event, $p_bug_id = null)
    {
        if (!plugin_config_get('mention_access_warning') || !$p_bug_id || !mention_enabled()) {
            return;
        }

        $t_settings = htmlspecialchars(json_encode([
            'bug_id' => (int)$p_bug_id,
            'check_url' => plugin_page('check_mentions'),
            'lang' => [
                'no_access' => plugin_lang_get('mention_no_access'),
                'no_access_private' => plugin_lang_get('mention_no_access_private'),
                'will_monitor' => plugin_lang_get('mention_will_monitor'),
                'unknown' => plugin_lang_get('mention_unknown'),
            ],
        ]), ENT_QUOTES);

        echo '<tr id="imatic-mention-access-row" hidden>'
            . '<td colspan="2">'
            . '<div id="imatic-mention-access-warning" class="alert alert-warning no-margin"></div>'
            . '</td>'
            . '</tr>';
        echo '<script id="imaticAutoMonitoringMentions" data-settings="' . $t_settings . '"'
            . ' src="' . plugin_file('mention_access_check.js') . '&v=' . $this->version . '"></script>';
    }


    public function event_bugnote_add_hook($p_event = null, $p_bug_id = null, $p_bugnote_id = null)
    {
        if (!$p_bug_id || !$p_bugnote_id) {
            return;
        }

        $t_user_ids = [];

        # The author of the note stays in the loop, otherwise he loses access to
        # the issue as soon as somebody else takes over as handler.
        if (plugin_config_get('automonitoring_when_commented')) {
            $t_user_ids[] = (int)bugnote_get_field($p_bugnote_id, 'reporter_id');
        }

        $t_limited_user_ids = [];
        $t_text = '';

        if (plugin_config_get('automonitoring_when_mentioned')) {
            $t_text = bugnote_get_text($p_bugnote_id);
            $t_all_mentioned_user_ids = array_map('intval', array_values(imatic_mention_get_users($t_text)));

            # Only users who can actually see the note. Being @mentioned must
            # not put somebody on the monitor list of an issue (or a private
            # note) they have no access to - core applies the same filter
            # before it mails the mentioned users (bugnote_process_mentions).
            $t_mentioned_user_ids = array_map('intval', imatic_mention_filter_users_with_access(
                $t_all_mentioned_user_ids,
                $p_bugnote_id
            ));

            foreach ($t_mentioned_user_ids as $t_mentioned_user_id) {
                $t_user_ids[] = $t_mentioned_user_id;
            }

            # The exception: users with a limited view, for whom monitoring is
            # exactly what gives the access.
            $t_limited_user_ids = imatic_mention_filter_users_gaining_access(
                $p_bug_id,
                array_diff($t_all_mentioned_user_ids, $t_mentioned_user_ids),
                bugnote_get_field($p_bugnote_id, 'view_state') == VS_PRIVATE
            );
        }

        imatic_add_monitoring_users($t_user_ids, $p_bug_id);

        # The core mailed the mentions before these users could see the note,
        # so it left them out; tell them now.
        $t_added_user_ids = imatic_mention_monitor_limited_users($p_bug_id, $t_limited_user_ids);
        if (!empty($t_added_user_ids)) {
            mention_process_user_mentions($p_bug_id, $t_added_user_ids, $t_text, []);
        }

        return true;
    }


    public function event_update_bug_hook($p_event = null, $p_existing_bug = null, $p_updated_bug = null)
    {
        if (!$p_updated_bug instanceof BugData) {
            return;
        }

        $this->imatic_automonitoring_when_assign($p_existing_bug, $p_updated_bug);
        $this->imatic_automonitoring_when_change_status($p_updated_bug);
        $this->imatic_automonitoring_when_mentioned_on_update($p_existing_bug, $p_updated_bug);
    }

    /**
     * Users whose mention was added to the issue texts by this update start
     * monitoring the issue and are told about the mention.
     *
     * Only mentions that were not in the texts before count, otherwise every
     * later edit of the description would mail the same people again.
     */
    private function imatic_automonitoring_when_mentioned_on_update($p_existing_bug, BugData $p_updated_bug)
    {
        if (!plugin_config_get('automonitoring_when_mentioned')) {
            return;
        }

        # Without the previous texts there is no telling which mentions are new.
        if (!$p_existing_bug instanceof BugData) {
            return;
        }

        $t_new_user_ids = array_diff(
            imatic_bug_mentioned_user_ids($p_updated_bug),
            imatic_bug_mentioned_user_ids($p_existing_bug)
        );

        if (empty($t_new_user_ids)) {
            return;
        }

        $t_bug_id = $p_updated_bug->id;
        $t_user_ids = access_has_bug_level_filter(config_get('view_bug_threshold'), $t_bug_id, $t_new_user_ids);

        imatic_add_monitoring_users($t_user_ids, $t_bug_id);

        # Users with a limited view see the issue once they monitor it.
        $t_user_ids = array_merge($t_user_ids, imatic_mention_monitor_limited_users(
            $t_bug_id,
            imatic_mention_filter_users_gaining_access($t_bug_id, array_diff($t_new_user_ids, $t_user_ids))
        ));

        if (plugin_config_get('mention_notification_when_updated')) {
            mention_process_user_mentions(
                $t_bug_id,
                $t_user_ids,
                imatic_bug_mention_text($p_updated_bug),
                array_diff($t_new_user_ids, $t_user_ids)
            );
        }
    }

    /**
     * Keep everybody involved in a handler change on the monitor list.
     *
     * Driven by the bug data carried by EVENT_UPDATE_BUG instead of $_POST, so
     * it works for every path into bug_update.php (inline "Assign to", the full
     * update form and the change status page) rather than only for the inline
     * dropdown that posts action_type=assign.
     */
    private function imatic_automonitoring_when_assign($p_existing_bug, BugData $p_updated_bug)
    {
        $t_old_handler_id = $p_existing_bug instanceof BugData ? (int)$p_existing_bug->handler_id : 0;
        $t_new_handler_id = (int)$p_updated_bug->handler_id;

        if ($t_old_handler_id === $t_new_handler_id) {
            return;
        }

        $t_user_ids = [];

        if (plugin_config_get('automonitoring_when_assigned')) {
            $t_user_ids[] = $t_new_handler_id;

            $t_self_automonitoring = plugin_config_get('self_automonitoring_when_assigned');

            if (!empty($t_self_automonitoring['allow'])) {
                $t_current_user_id = auth_get_current_user_id();
                $t_threshold = $this->self_automonitoring_threshold($t_self_automonitoring);

                if (access_get_global_level($t_current_user_id) >= $t_threshold) {
                    $t_user_ids[] = $t_current_user_id;
                }
            }
        }

        # The previous handler loses the access he had through being the handler,
        # so hand him monitoring instead of dropping him off the issue.
        if (plugin_config_get('automonitoring_when_unassigned')) {
            $t_user_ids[] = $t_old_handler_id;
        }

        imatic_add_monitoring_users($t_user_ids, $p_updated_bug->id);
    }

    /**
     * The config key used to be misspelled as 'access_lever', which made the
     * lookup return null and the threshold check pass for everyone. Read the
     * correct key but keep honouring the old one for installations that already
     * stored it in the plugin config table.
     */
    private function self_automonitoring_threshold(array $p_config): int
    {
        if (isset($p_config['access_level'])) {
            return (int)$p_config['access_level'];
        }

        if (isset($p_config['access_lever'])) {
            return (int)$p_config['access_lever'];
        }

        return NOBODY;
    }

    private function imatic_automonitoring_when_change_status(BugData $p_updated_bug)
    {
        if (!plugin_config_get('automonitoring_when_change_status')) {
            return;
        }

        if ((int)$p_updated_bug->status >= RESOLVED) {
            return;
        }

        $t_user_ids = [];

        if (plugin_config_get('self_automonitoring_when_change_status')) {
            $t_user_ids[] = auth_get_current_user_id();
        }

        $t_user_ids[] = (int)$p_updated_bug->handler_id;

        imatic_add_monitoring_users($t_user_ids, $p_updated_bug->id);
    }

    /*
     *  This add automonitoring to user when he move the issue to another project
     *  It is prevent to add monitoring to user who is not in the project ( if user move the issue to another project)
     *  It is prevent before lost access to the issue (if user move the issue to another project, where he does not have access)
     */
    public function event_bug_action_hook()
    {
        if (!plugin_config_get('atomonitoring_when_move_to_another_project')) {
            return;
        }

        $this->imatic_add_monitoring_when_move_to_another_project();

        return $_POST;
    }
    private function imatic_add_monitoring_when_move_to_another_project(): void
    {
        if (isset($_POST['action']) && !empty($_POST['action'])) {
            $action = $_POST['action'];

            if ($action == self::MOVE_ACTION) {
                $current_user_username = user_get_name(auth_get_current_user_id());

                $bugIds = $_POST['bug_arr'];

                foreach ($bugIds as $bugId) {

                    if ($current_user_username && $bugId) {
                        imatic_add_monitoring($current_user_username, $bugId);
                    }
                }
            }
        }
    }

    public function event_bug_add_hook($p_event, BugData $p_bug, $p_bug_id)
    {
        $t_user_ids = [];

        if (plugin_config_get('automonitoring_when_created')) {
            $t_user_ids[] = (int)$p_bug->reporter_id;
        }

        # The core has already mailed the mentioned users at this point, here
        # they are only put on the monitor list, as with a mention in a note.
        if (plugin_config_get('automonitoring_when_mentioned')) {
            $t_mentioned_user_ids = access_has_bug_level_filter(
                config_get('view_bug_threshold'),
                $p_bug_id,
                imatic_bug_mentioned_user_ids($p_bug)
            );

            foreach ($t_mentioned_user_ids as $t_mentioned_user_id) {
                $t_user_ids[] = (int)$t_mentioned_user_id;
            }
        }

        imatic_add_monitoring_users($t_user_ids, $p_bug_id);

        # Mentioned users with a limited view: monitoring gives them the access
        # the core missed when it mailed the mentions of the new issue.
        if (plugin_config_get('automonitoring_when_mentioned')) {
            $t_all_mentioned_user_ids = imatic_bug_mentioned_user_ids($p_bug);
            $t_added_user_ids = imatic_mention_monitor_limited_users(
                $p_bug_id,
                imatic_mention_filter_users_gaining_access(
                    $p_bug_id,
                    array_diff($t_all_mentioned_user_ids, array_map('intval', $t_user_ids))
                )
            );

            if (!empty($t_added_user_ids)) {
                mention_process_user_mentions($p_bug_id, $t_added_user_ids, imatic_bug_mention_text($p_bug), []);
            }
        }
    }
}
