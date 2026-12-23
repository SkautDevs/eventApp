<?php

declare(strict_types=1);

namespace App\Module\Info;

use App\EventConfig;
use App\Module\MenuItem;
use App\Module\ModuleInterface;
use Slim\App;

/**
 * Nástěnka, the third tab: one screen (ShowAction) with an address for each of its views.
 * Notifikace (/nastenka) lists what the organisers sent; Rozcestník (/nastenka/rozcestnik)
 * holds the crisis contact, the quick links and the FAQ; and an event with `inbox` has
 * Zprávy (/nastenka/zpravy, registered by InboxModule). The tab lists the other views'
 * addresses as its aliases.
 */
final class InfoModule implements ModuleInterface
{
    public function __construct(private readonly EventConfig $event) {}

    public static function key(): string
    {
        return 'info';
    }

    public function menuItem(): MenuItem
    {
        return new MenuItem(self::key(), 'Nástěnka', 'info', 'fas fa-thumbtack', 30, ['info-links', ...($this->event->isEnabled('inbox') ? ['inbox'] : [])]);
    }

    public function script(): string
    {
        return 'info/index.js';
    }

    public function stylesheet(): string
    {
        return 'info.css';
    }

    /** @param App<\Psr\Container\ContainerInterface|null> $app */
    public function registerRoutes(App $app): void
    {
        $app->get('/nastenka', ShowAction::class)->setName('info')
            ->setArgument('view', 'news');
        $app->get('/nastenka/rozcestnik', ShowAction::class)->setName('info-links')
            ->setArgument('view', 'links')->setArgument('screen', '/nastenka');
    }
}
