<?php

declare(strict_types=1);

use Illuminate\Support\Facades\DB;
use Tests\TestCase;

uses(TestCase::class);

/*
 * M6.13 (H19): every column that holds a person (`sub` or `*_sub`) is either emptied when ventSSO
 * erases the account (an AccountErased listener deletes the row or nulls the column — covered by
 * tests/Feature/Accounts/AccountErasureTest), or kept on purpose, with the reason. A new column on
 * neither list fails here: decide what erasure does with it before it ships.
 */
const ERASED = [
    'account_org_guests.sub' => 'Accounts: EraseAccount deletes the guest marks',
    'ai_requests.sub' => 'Tasks: ForgetErasedAssistantRequests nulls it',
    'calendar_feeds.sub' => 'Tasks: ForgetErasedIntegrations',
    'comment_reactions.sub' => 'Collaboration: ForgetErasedReactions',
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
    'sidebar_preferences.sub' => 'Tenancy: ForgetErasedMember → ProjectMemberships::forget, per workspace',
    'task_field_values.value_sub' => 'Fields: ForgetErasedFieldValues empties person fields',
    'task_followers.sub' => 'Tasks: ForgetErasedAssignments',
    'task_reminders.sub' => 'Tasks: ForgetErasedReminders',
    'tasks.assignee_sub' => 'Tasks: ForgetErasedAssignments unassigns open tasks; completed tasks keep the history as "Deleted user" (owner decision 2026-12-01, HUMAN-QUEUE H19)',
    'undo_tokens.sub' => 'Platform: ForgetErasedKeys',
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
];

it('knows what erasure does with every column that holds a person', function () {
    $columns = array_map(fn (object $c): string => $c->table_name.'.'.$c->column_name, DB::connection('pgsql_owner')->select(
        "select table_name, column_name from information_schema.columns
          where table_schema = 'public' and (column_name = 'sub' or column_name like '%\\_sub')
          order by table_name, column_name",
    ));
    $listed = [...array_keys(ERASED), ...array_keys(KEPT_ON_PURPOSE)];

    expect($columns)->not->toBeEmpty()
        ->and(array_values(array_diff($columns, $listed)))->toBe([])
        ->and(array_intersect(array_keys(ERASED), array_keys(KEPT_ON_PURPOSE)))->toBe([])
        // a column that is gone leaves the lists too (they stay the truth)
        ->and(array_values(array_diff($listed, $columns)))->toBe([]);
});
