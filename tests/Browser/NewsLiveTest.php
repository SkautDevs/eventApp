<?php

declare(strict_types=1);

namespace Tests\Browser;

use App\Push\MessageRepository;
use App\Storage\Database;
use App\Storage\Migrator;
use PHPUnit\Framework\Attributes\Group;

/** A push arrives while Informace or Domů is open: the message appears without a reload. */
#[Group('browser')]
final class NewsLiveTest extends BrowserTestCase
{
    public function testAPushBringsTheNewMessageWithoutAReload(): void
    {
        self::visit('/korbo26/informace');
        self::script('window.__noReload = 1;');

        $pdo = Database::open(dirname(__DIR__, 2) . '/' . self::DATABASE);
        (new Migrator())->migrate($pdo);
        (new MessageRepository($pdo))->add(
            event: 'korbo26',
            programmeId: null,
            role: null,
            subcamp: null,
            pending: null,
            targetLabel: 'Všem',
            title: 'Zpráva z testu',
            body: 'Nástup v 18:00 u stožáru.',
            signature: 'test',
            sent: 1,
            removed: 0,
            unreached: null,
        );

        // what the worker posts after it has shown the notification
        self::script("navigator.serviceWorker.dispatchEvent(new MessageEvent('message', {data: {type: 'news-updated', programme: null}}));");

        self::waitFor('return [...document.querySelectorAll(\'[data-screen="/korbo26/informace"] .news strong\')].some(el => el.textContent === arguments[0]);', ['Zpráva z testu']);
        self::assertSame(1, self::script('return window.__noReload;'));
    }

    /**
     * Before the start the first notifikace puts a card and a link above Domů's highlight
     * links, and hiding it takes them away. The highlight link out of the app stays the same
     * element through both, with its target and the focus, and the new link stays in the app.
     */
    public function testTheFirstMessageOnDomuLeavesTheHighlightLinksAlone(): void
    {
        self::freezeServerClock(self::BLOCKS_OPEN);
        self::visit('/blocks/');
        self::waitFor('return document.readyState === "complete";');
        $links = <<<'JS'
            return Array.from(document.querySelectorAll('[data-screen="/blocks/"] > p > a'), a => [a.textContent.trim(), a.getAttribute('target'), a === window.__web, a === document.activeElement]);
            JS;
        self::script('window.__web = document.querySelector(\'a.highlight[href="https://web.example/"]\'); window.__web.focus();');
        $highlights = [['Web akce', '_blank', true, true], ['Pomoc', null, false, false]];
        self::assertSame($highlights, self::script($links));

        $pdo = Database::open(dirname(__DIR__, 2) . '/' . self::DATABASE);
        (new Migrator())->migrate($pdo);
        $messages = new MessageRepository($pdo);
        $messages->add(event: 'blocks', programmeId: null, role: null, subcamp: null, pending: null, targetLabel: 'Všem', title: 'První zpráva', body: 'tělo', signature: 'test', sent: 1, removed: 0, unreached: null, at: new \DateTimeImmutable('2027-04-01 11:00:00'));
        $updated = "navigator.serviceWorker.dispatchEvent(new MessageEvent('message', {data: {type: 'news-updated', programme: null}}));";
        self::script($updated);
        self::waitFor('return document.querySelector(\'[data-screen="/blocks/"] .news\') !== null;');
        self::assertSame([['Všechny notifikace', null, false, false], ...$highlights], self::script($links));

        self::assertTrue($messages->setHidden('blocks', $messages->visible('blocks')[0]->id, true, 'test'));
        self::script($updated);
        self::waitFor('return document.querySelector(\'[data-screen="/blocks/"] .news\') === null;');
        self::assertSame($highlights, self::script($links));
    }
}
