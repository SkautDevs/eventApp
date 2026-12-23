<?php

declare(strict_types=1);

namespace App\Module\Home;

use App\Module\Home\View\Checklist as ChecklistView;
use App\Module\Home\View\ChecklistItem;
use App\Module\Programs\Times;
use App\Program\Block;
use App\Program\Deal;
use App\Program\Participant;
use App\Program\Pending;
use App\Program\Registration;
use App\Program\RegistrationWindow;
use App\Time\Zone;

/**
 * Domů's checklist: the login, the registration's status, each deal and the blocks to pick.
 * Pure.
 */
final class Checklist
{
    /** The states in the order their items are listed. */
    private const array ORDER = ['todo' => 0, 'waiting' => 1, 'done' => 2];

    /**
     * Null when there is nothing to list: a paired reader who could not be read, or one of
     * whom nothing is known that makes an item.
     *
     * @param Participant|null $reader null when not paired, or not read
     * @param list<Block> $blocks the reader's, of Pending::blocksFor()
     * @param string|null $kissjUrl null leaves the KissJ items without a link
     * @param string|null $choiceUrl Výběr; null for an event without `programs`
     */
    public static function build(
        bool $paired,
        ?Participant $reader,
        array $blocks,
        RegistrationWindow $window,
        \DateTimeImmutable $now,
        ?string $kissjUrl,
        string $profileUrl,
        ?string $choiceUrl,
    ): ?ChecklistView {
        if (!$paired) {
            return self::listed([new ChecklistItem('login', 'todo', 'Přihlas se do aplikace', $profileUrl, false)]);
        }
        if ($reader === null) {
            return null;
        }

        $items = array_values(array_filter([
            self::status($reader->registration, $kissjUrl),
            ...array_map(static fn(Deal $deal): ChecklistItem => self::deal($deal, $kissjUrl), $reader->registration->deals ?? []),
            $choiceUrl === null ? null : self::programmes($reader, $blocks, $window, $now, $choiceUrl),
        ]));

        return $items === [] ? null : self::listed($items);
    }

    /** @param non-empty-list<ChecklistItem> $items in the order of the spec's table, kept within a state */
    private static function listed(array $items): ChecklistView
    {
        usort($items, static fn(ChecklistItem $a, ChecklistItem $b): int => (self::ORDER[$a->state] ?? 0) <=> (self::ORDER[$b->state] ?? 0));

        return new ChecklistView($items, array_all($items, static fn(ChecklistItem $item): bool => $item->state === 'done'));
    }

    private static function status(?Registration $registration, ?string $kissjUrl): ?ChecklistItem
    {
        return match ($registration?->status) {
            'open' => new ChecklistItem('status', 'todo', 'Dokonči registraci v KissJ', $kissjUrl, $kissjUrl !== null),
            'closed' => new ChecklistItem('status', 'waiting', 'Registrace čeká na schválení', null, false),
            'approved' => new ChecklistItem('status', 'todo', 'Zaplať registraci', $kissjUrl, $kissjUrl !== null),
            'paid' => new ChecklistItem('status', 'done', 'Registrace je zaplacená', null, false),
            default => null,
        };
    }

    private static function deal(Deal $deal, ?string $kissjUrl): ChecklistItem
    {
        $href = $deal->done ? null : $deal->url ?? $kissjUrl;

        return new ChecklistItem('deal-' . $deal->slug, $deal->done ? 'done' : 'todo', $deal->name, $href, $href !== null);
    }

    /**
     * None for a reader with nothing to pick, for one who cannot enrol yet (the status item
     * comes first), and while the window is over or not set.
     *
     * @param list<Block> $blocks
     */
    private static function programmes(Participant $reader, array $blocks, RegistrationWindow $window, \DateTimeImmutable $now, string $choiceUrl): ?ChecklistItem
    {
        if ($blocks === [] || !Pending::mayEnrol($reader)) {
            return null;
        }
        $state = $window->state($now);
        if ($state === 'before' && $window->start !== null) {
            $start = $window->start->setTimezone(Zone::prague())->format('j. n. \\v ' . Times::CLOCK);

            return new ChecklistItem('programmes', 'waiting', 'Výběr programů začne ' . $start, null, false);
        }
        if ($state !== 'open') {
            return null;
        }
        $missing = Pending::missingBlocks($reader, $blocks);

        return $missing === 0
            ? new ChecklistItem('programmes', 'done', 'Programy máš vybrané', null, false)
            : new ChecklistItem('programmes', 'todo', 'Zbývá ti vybrat ' . self::blockCount($missing), $choiceUrl, false);
    }

    /** `1 blok`, `2 bloky`, `5 bloků`. */
    private static function blockCount(int $count): string
    {
        return $count . ' ' . match (true) {
            $count === 1 => 'blok',
            $count >= 2 && $count <= 4 => 'bloky',
            default => 'bloků',
        };
    }
}
