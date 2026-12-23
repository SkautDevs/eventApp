<?php

declare(strict_types=1);

namespace App\Module\Programs\View;

use App\Toast\Toast;

/**
 * Everything templates/programs.twig is rendered with, one property per template variable:
 * the view the page paints first (`overview`, `timeline`, `choice` or `list`), the default
 * view of the screen's own address, whether the event has blocks and so a Výběr, the
 * instant its first day starts (DATE_ATOM, null without dates), Výběr's blocks and, for a
 * paired reader while the registration window is not open, its line (null otherwise), the schedule's (Schedule) with every sheet completed, the notice of what could
 * not be read, whether the programme list could not be read at all, whether the reader is paired
 * and whether their own list was read, and the toast a register, unregister or swap left.
 * ShowAction renders get_object_vars() of it. The lists stay PHP lists: the template asks
 * whether they are empty.
 */
final readonly class ProgramsPage
{
    /**
     * @param 'overview'|'timeline'|'choice'|'list' $view
     * @param 'choice'|'timeline' $defaultView
     * @param list<ChoiceBlock> $choice
     * @param list<TimelinePage> $pages
     * @param list<Day> $overview
     * @param list<Day> $days
     * @param list<Sheet> $details
     */
    public function __construct(
        public string $view,
        public string $defaultView,
        public bool $hasChoice,
        public ?string $eventStart,
        public array $choice,
        public ?string $choiceNotice,
        public array $pages,
        public ?string $activePage,
        public array $overview,
        public ?string $activeOverview,
        public array $days,
        public ?string $activeDay,
        public array $details,
        public ?string $notice,
        public bool $programmesUnavailable,
        public bool $isLogged,
        public bool $mineRead,
        public ?Toast $toast,
    ) {}
}
