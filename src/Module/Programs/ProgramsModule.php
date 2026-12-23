<?php

declare(strict_types=1);

namespace App\Module\Programs;

use App\Module\MenuItem;
use App\Module\ModuleInterface;
use Slim\App;

/**
 * The single Program screen (/programy, with an address under it for each of its views).
 *
 * The screen renders its views into one page and switches between them client side:
 * Seznam, a list of everything by day; Harmonogram, a Gantt-style timeline of
 * everything; Výběr, the event's blocks, only on an event that has some; and Moje, the
 * same list as Seznam of the programmes the logged-in participant is registered for. All grouping happens in PHP (ScheduleBuilder and the builders it
 * calls) — the template only walks an already-shaped view model. The screen is
 * ShowAction; the sheet's register, unregister and swap forms are RegisterAction,
 * UnregisterAction and SwapAction.
 */
final class ProgramsModule implements ModuleInterface
{
    public static function key(): string
    {
        return 'programs';
    }

    public function menuItem(): MenuItem
    {
        return new MenuItem(self::key(), 'Program', 'programs', 'far fa-calendar-alt', 10, ['programs-overview', 'programs-timeline', 'programs-choice', 'programs-mine']);
    }

    public function script(): string
    {
        return 'programs/index.js';
    }

    public function stylesheet(): string
    {
        return 'programs.css';
    }

    /** @param App<\Psr\Container\ContainerInterface|null> $app */
    public function registerRoutes(App $app): void
    {
        // One screen, five addresses: each view has a path of its own, and the view it
        // names is the one the page paints first; the screen's own path names none and
        // paints the default (DefaultView). `screen` names the screen the four are views
        // of (ScreenAliasMiddleware), so all of them render as /programy.
        $app->get('/programy', ShowAction::class)->setName('programs');
        $app->get('/programy/seznam', ShowAction::class)->setName('programs-overview')
            ->setArgument('view', 'overview')->setArgument('screen', '/programy');
        $app->get('/programy/harmonogram', ShowAction::class)->setName('programs-timeline')
            ->setArgument('view', 'timeline')->setArgument('screen', '/programy');
        $app->get('/programy/vyber', ShowAction::class)->setName('programs-choice')
            ->setArgument('view', 'choice')->setArgument('screen', '/programy');
        $app->get('/programy/moje', ShowAction::class)->setName('programs-mine')
            ->setArgument('view', 'list')->setArgument('screen', '/programy');

        // Registration from the sheet: a plain form POST, so the worker's purge-on-write and
        // the loader's "every non-GET is a navigation" keep every screen consistent. The
        // outcome waits in the session as a toast, and the redirect lands on the
        // programme's deep link, which reopens its sheet under that toast.
        $app->post('/programy/{id:[0-9]+}/prihlasit', RegisterAction::class)->setName('program-register');
        $app->post('/programy/{id:[0-9]+}/odhlasit', UnregisterAction::class)->setName('program-unregister');
        $app->post('/programy/{id:[0-9]+}/vymenit', SwapAction::class)->setName('program-swap');
    }
}
