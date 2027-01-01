<?php

declare(strict_types=1);

use Illuminate\Support\Facades\DB;
use Tests\TestCase;

uses(TestCase::class);

/*
 * M6.13 (H19): every column that holds a person — named `sub`, `*_sub`, `*_subs`, `*_by` or
 * containing `email` (review S2) — is either emptied when ventSSO erases the account (an
 * AccountErased listener deletes the row or nulls the column — covered by
 * tests/Feature/Accounts/AccountErasureTest), or kept on purpose, with the reason. A new column on
 * neither list fails here: decide what erasure does with it before it ships.
 *
 * Known limit: a sub inside a JSON / JSONB value is not a column and is not listed here. What
 * covers those: notifications.data goes with the person's notifications (ForgetErasedNotifications)
 * and other people's lines name a system or deleted actor; mentions inside Tiptap bodies (comments,
 * descriptions, docs, posts) are relabelled "Deleted user" (RelabelErasedMentions,
 * RelabelErasedInDescriptions); webhook_deliveries.payload (text JSON: member.joined, comment author) is emptied and its delivery closed by EndWebhooksOfCreator::erased when it names the erased sub in quotes (AccountErasureTest); saved view filters are scrubbed (ScrubErasedFromFilters, and ForgetErasedSavedViews for saved_views.config);
 * user_profiles.ui_prefs is reset by EraseAccount; audit_logs before / after keep ids only
 * (append-only trail). A new JSON field holding subs needs its own erasure step and test.
 */
const ERASED = [
    'account_erasures.email' => 'Accounts: ErasePendingAccountsCommand nulls it once the erasure is done',
    'import_runs.token_sub' => 'Import: ForgetErasedHandOvers forgets the token and whose it was',
    'import_pending_assignees.email' => 'Import: ForgetErasedHandOvers deletes the hand-overs to the erased address',
    'invitations.email' => 'Tenancy: ForgetErasedMember deletes invitations to the erased address (when ventTask knew it)',
    'oauth_connections.account_email' => 'Files: ForgetCloudDrive deletes the connection',
    'user_profiles.email' => 'Accounts: EraseAccount nulls it at once',
    'account_org_guests.sub' => 'Accounts: EraseAccount deletes the guest marks',
    'api_tokens.owner_sub' => 'Api: EndApiTokensWithAccess::erased deletes the erased person\'s keys (M7.6)',
    'ai_requests.sub' => 'Tasks: ForgetErasedAssistantRequests nulls it',
    'public_board_links.created_by' => 'Tasks: ForgetErasedPublicBoardLinks nulls it (the link stays with the project)',
    'calendar_feeds.sub' => 'Tasks: ForgetErasedIntegrations',
    'claude_project_links.created_by' => 'Tasks: ForgetErasedClaudeLinks nulls it (the link stays with the workspace)',
    'comment_reactions.sub' => 'Collaboration: ForgetErasedReactions',
    'crdt_snapshots.author_sub' => 'Realtime: ForgetErasedCrdtAuthors nulls it',
    'crdt_subjects.checkpoint_by' => 'Realtime: ForgetErasedCrdtAuthors nulls it',
    'crdt_updates.author_sub' => 'Realtime: ForgetErasedCrdtAuthors nulls it',
    'digest_runs.sub' => 'Notifications: ForgetErasedNotifications',
    'favorites.sub' => 'Tenancy: ForgetErasedMember → ProjectMemberships::forget, per workspace',
    'forms.assignee_sub' => 'Tasks: ForgetErasedAssignments nulls the form assignee',
    'idempotency_keys.sub' => 'Platform: ForgetErasedKeys',
    'inbound_addresses.sub' => 'Tasks: ForgetErasedIntegrations',
    'member_capacity.sub' => 'Tasks: ForgetErasedReminders',
    'mentions.sub' => 'Collaboration: ForgetErasedReactions',
    'my_day_entries.sub' => 'Tasks: ForgetErasedMyDay',
    'notification_deliveries.sub' => 'Notifications: ForgetErasedNotifications',
    'notification_mutes.sub' => 'Notifications: ForgetErasedNotifications',
    'notification_preferences.sub' => 'Notifications: ForgetErasedNotifications',
    'notifications.sub' => 'Notifications: ForgetErasedNotifications',
    'oauth_connections.sub' => 'Files: ForgetCloudDrive',
    'post_reactions.sub' => 'Collaboration: ForgetErasedReactions',
    'project_members.sub' => 'Tenancy: ForgetErasedMember → ProjectMemberships::forget',
    'project_templates.owner_sub' => 'Projects: ForgetErasedTemplates deletes the personal ones; a workspace or project template stays with the workspace (author shown as "Deleted user")',
    'push_subscriptions.sub' => 'Notifications: ForgetErasedNotifications',
    'recent_items.sub' => 'Search: ForgetErasedRecents',
    // M7.3: personal views go (with the membership too); a shared one stays with the project, its author nulled; filters scrubbed.
    'saved_views.owner_sub' => 'Projects: ForgetErasedSavedViews deletes the personal ones and nulls the author of shared ones; ProjectMemberships::forget deletes the personal ones; taken out of one project only (undoable), they stay behind its 404 and come back with the membership',
    'sidebar_preferences.sub' => 'Tenancy: ForgetErasedMember → ProjectMemberships::forget, per workspace',
    'task_field_values.value_sub' => 'Fields: ForgetErasedFieldValues empties person fields',
    'task_followers.sub' => 'Tasks: ForgetErasedAssignments',
    // M7.2a (ADR-0027): open tasks lose the row (the next steps up); a done one keeps it, like assignee_sub (H71).
    'task_assignees.sub' => 'Tasks: ForgetErasedAssignments',
    'task_reminders.sub' => 'Tasks: ForgetErasedReminders',
    'tasks.assignee_sub' => 'Tasks: ForgetErasedAssignments unassigns open tasks; completed tasks keep the history as "Deleted user" (owner decision 2026-12-01, HUMAN-QUEUE H19)',
    'undo_tokens.sub' => 'Platform: ForgetErasedKeys',
    // M7.7 (ADR-0021): an endpoint speaks for its creator — erased: no creator, switched off.
    'webhook_endpoints.created_by' => 'Api: EndWebhooksOfCreator nulls it and switches the endpoint off',
    'webhook_endpoints.deleted_by' => 'Api: EndWebhooksOfCreator nulls it',
    'webhook_deliveries.built_for' => 'Api: EndWebhooksOfCreator::erased nulls it and the body; a body that names the person (member.joined, comment author) is emptied whoever it was built for',
    // M7.8 (ADR-0022): a rule runs as its creator — erased: no creator, paused (never deleted).
    'automation_rules.created_by' => 'Tasks: PauseAutomationsOfCreator nulls it and pauses the rule',
    'automation_rules.deleted_by' => 'Tasks: PauseAutomationsOfCreator nulls it',
    'user_out_of_office.delegate_sub' => 'Accounts: EraseAccount',
    'user_out_of_office.sub' => 'Accounts: EraseAccount',
    'view_preferences.sub' => 'Projects: own views with the membership; others\' filters scrubbed (ScrubErasedFromFilters)',
    'workspace_members.sub' => 'Tenancy: ForgetErasedMember',
];

const KEPT_ON_PURPOSE = [
    'account_erasures.sub' => 'the erasure queue itself: makes the erasure idempotent; name and e-mail are nulled when done',
    'user_profiles.sub' => 'the tombstone: erased_at set, every personal field emptied; ventSSO ids are not reused',
    'activities.actor_sub' => 'authorship of the workspace\'s history, shown as "Deleted user" (spec 18)',
    'audit_logs.actor_sub' => 'append-only audit trail (security, spec 18): the id only, no personal data',
    'comments.author_sub' => 'what they wrote stays with the workspace as "Deleted user" (spec 18)',
    'notifications.actor_sub' => 'other people\'s notifications keep "who did it" as "Deleted user"',
    'project_doc_versions.author_sub' => 'page history stays with the workspace as "Deleted user"',
    'project_posts.author_sub' => 'what they wrote stays with the workspace as "Deleted user"',
    'project_status_updates.author_sub' => 'what they wrote stays with the workspace as "Deleted user"',
    'time_entries.sub' => 'the project\'s logged minutes stay (notes are emptied, running timer goes)',
    'workspaces.created_by_sub' => 'who created the workspace: history, shown as "Deleted user"',
    // Authorship and history (review S2): the workspace's record of who did what, shown as "Deleted user" (spec 18).
    'api_tokens.revoked_by' => 'M7.6: who revoked someone\'s key (an admin, or "system") — security history; the row goes 30 days after (api-tokens:prune)',
    'comments.deleted_by' => 'moderation history: who removed a comment',
    'comments.pinned_by' => 'who pinned a comment: history',
    'custom_fields.created_by' => 'authorship of a workspace field',
    'drive_links.deleted_by' => 'trash history; goes with the link',
    'drive_links.linked_by' => 'who linked a Drive file: authorship',
    'export_runs.created_by' => 'who asked for an export: the run is the workspace\'s record; its file link expires in 24 h',
    'file_pins.created_by' => 'authorship of a proofing pin',
    'file_pins.deleted_by' => 'trash history; goes with the pin',
    'file_pins.resolved_by' => 'review history: who resolved the pin',
    'files.deleted_by' => 'trash history; goes with the file',
    'files.uploaded_by' => 'authorship of an attachment',
    'form_submissions.submitter_email' => 'an outside submitter\'s address given on a public form — not a ventTask account and not tied to a sub; the workspace\'s data',
    'forms.created_by' => 'authorship of a form',
    'forms.deleted_by' => 'trash history; goes with the form',
    'import_runs.created_by' => 'who ran an import: the run is the undo record',
    'invitations.accepted_by' => 'membership history: who accepted',
    'invitations.invited_by' => 'membership history: who invited',
    'invite_links.created_by' => 'who made an invite link: history',
    'labels.created_by' => 'authorship of a workspace label',
    'member_capacity.updated_by' => 'who last set someone\'s capacity: history (the erased person\'s own row goes)',
    'project_docs.created_by' => 'authorship of a page',
    'project_docs.deleted_by' => 'trash history; goes with the page (30-day purge)',
    'project_docs.updated_by' => 'who last edited a page: history',
    'project_folders.created_by' => 'authorship of a folder',
    'project_posts.deleted_by' => 'trash history; goes with the post',
    'project_posts.pinned_by' => 'who pinned a post: history',
    'project_status_updates.deleted_by' => 'trash history; goes with the update',
    'project_templates.deleted_by' => 'trash history; goes with the template',
    'projects.created_by' => 'authorship of a project',
    'projects.deleted_by' => 'trash history; goes with the project (30-day purge)',
    'task_dependencies.created_by' => 'who linked two tasks: history',
    'tasks.approval_decided_by' => 'approval history: who decided',
    'tasks.completed_by' => 'history: who completed the task',
    'tasks.created_by' => 'authorship of a task',
    'tasks.deleted_by' => 'trash history; goes with the task (30-day purge)',
    'workspace_integrations.updated_by' => 'who last changed an integration: history',
    'workspaces.deleted_by' => 'M6.12: who deleted the workspace — the 30-day restore window\'s record; PurgeWorkspaces nulls it (tombstone)',
];

it('knows what erasure does with every column that holds a person', function () {
    $columns = array_map(fn (object $c): string => $c->table_name.'.'.$c->column_name, DB::connection('pgsql_owner')->select(
        "select table_name, column_name from information_schema.columns
          where table_schema = 'public' and (column_name = 'sub' or column_name like '%\\_sub' or column_name like '%\\_subs'
               or column_name like '%\\_by' or column_name like '%\\_for' or column_name like '%email%')
          order by table_name, column_name",
    ));
    $listed = [...array_keys(ERASED), ...array_keys(KEPT_ON_PURPOSE)];

    expect($columns)->not->toBeEmpty()
        ->and(array_values(array_diff($columns, $listed)))->toBe([])
        ->and(array_intersect(array_keys(ERASED), array_keys(KEPT_ON_PURPOSE)))->toBe([])
        // a column that is gone leaves the lists too (they stay the truth)
        ->and(array_values(array_diff($listed, $columns)))->toBe([]);
});
