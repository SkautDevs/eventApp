<?php

declare(strict_types=1);

namespace App\Module\Admin\View;

use App\Push\Message;

/**
 * Everything templates/admin-notify.twig is rendered with, one property per template
 * variable: the CSRF token and the form's one-time nonce, a notice, the last send's result
 * (null when none was flashed), the form's errors and values, the Dosah table (`Všem`
 * first, then one row per role, per subcamp and per reminder), the roles, the subcamps, the
 * reminders and the programme picker by day for Komu, whether one of the programmes is open,
 * which gives Komu its help line, and whether the programmes could not be read, one page of
 * the message log with its number and whether an older page exists, and the participants'
 * messages (null for an event without `inbox`). AdminPageRenderer renders get_object_vars()
 * of it.
 */
final readonly class AdminPage
{
    /**
     * @param list<string> $errors
     * @param list<ReachRow> $reach
     * @param list<RoleOption> $roles
     * @param list<SubcampOption> $subcamps
     * @param list<ReminderTarget> $reminders
     * @param list<ProgrammeGroup> $groups
     * @param list<Message> $log
     */
    public function __construct(
        public string $csrf,
        public string $nonce,
        public ?string $notice,
        public ?NotifyResult $result,
        public array $errors,
        public FormValues $values,
        public array $reach,
        public array $roles,
        public array $subcamps,
        public array $reminders,
        public array $groups,
        public bool $hasOpenProgramme,
        public bool $programmesUnavailable,
        public array $log,
        public int $page,
        public bool $hasOlder,
        public ?InboxSection $inbox,
    ) {}
}
