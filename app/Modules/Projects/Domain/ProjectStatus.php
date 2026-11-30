<?php

declare(strict_types=1);

namespace App\Modules\Projects\Domain;

/** M6.3 N6 (spec 23.3, Figma 140:21393): a project's status, as its latest status update says. */
final class ProjectStatus
{
    public const ALL = ['on_track', 'at_risk', 'off_track', 'on_hold', 'complete'];

    /** The author edits an update this long after posting it (dev note 2). */
    public const EDIT_MINUTES = 15;
}
