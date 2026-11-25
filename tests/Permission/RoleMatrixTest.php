<?php

declare(strict_types=1);

$roles = ['owner', 'admin', 'member', 'guest'];
$actions = [
    'billing.manage', 'members.invite', 'guests.invite', 'members.change_role', 'members.remove',
    'projects.create', 'projects.view_private_uninvited', 'labels.manage', 'import.run',
    'export.workspace', 'tasks.private.manage', 'workspace.delete',
];

foreach ($roles as $role) {
    foreach ($actions as $action) {
        it("decides {$action} for {$role} as in spec 5.3 — M3.2")->todo();
    }
}
