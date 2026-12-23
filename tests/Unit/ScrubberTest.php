<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Telemetry\Scrubber;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Sentry\Event;

final class ScrubberTest extends TestCase
{
    public function testTheAppsSecretsAreReplacedWhereverTheyAppear(): void
    {
        $event = Event::createEvent();
        $event->setTransaction('GET /korbo26/admin/notify?token=abc');
        $event->setRequest([
            // not an admin route: those have their whole body replaced (see the admin tests below)
            'url' => 'https://app.example/korbo26/profil/propojit?token=abc&page=2',
            'method' => 'POST',
            'query_string' => 'token=abc&page=2',
            'data' => ['token' => 'abc', 'return' => 'programy'],
            'headers' => ['Authorization' => ['Bearer key'], 'cookie' => 'eventapp=session', 'Accept' => ['text/html']],
        ]);
        $event->setContext('http', ['url' => 'https://app.example/korbo26/admin/notify?token=abc']);
        $event->setMessage('failed for %s', ['https://app.example/?token=abc'], 'failed for https://app.example/?token=abc');

        $scrubbed = Scrubber::scrub($event);

        $request = $scrubbed->getRequest();
        self::assertSame('GET /korbo26/admin/notify?token=<redacted>', $scrubbed->getTransaction());
        self::assertSame('https://app.example/korbo26/profil/propojit?token=<redacted>&page=2', $request['url']);
        self::assertSame('token=<redacted>&page=2', $request['query_string']);
        self::assertSame(['token' => '<redacted>', 'return' => 'programy'], $request['data']);
        self::assertSame(['Authorization' => '<redacted>', 'cookie' => '<redacted>', 'Accept' => ['text/html']], $request['headers']);
        self::assertSame('https://app.example/korbo26/admin/notify?token=<redacted>', $scrubbed->getContexts()['http']['url']);
        self::assertSame(['https://app.example/?token=<redacted>'], $scrubbed->getMessageParams());
        self::assertSame('failed for https://app.example/?token=<redacted>', $scrubbed->getMessageFormatted());
    }

    public function testTheLoginCodeIsScrubbed(): void
    {
        $token = str_repeat('ab12', 16);
        $address = 'https://app.example/blocks/prihlaseni?kod=' . $token;
        $event = Event::createEvent();
        $event->setRequest([
            'url' => $address,
            'method' => 'GET',
            'query_string' => 'kod=' . $token,
            'headers' => ['Referer' => [$address], 'Accept' => ['text/html']],
        ]);
        $event->setBreadcrumb([
            new \Sentry\Breadcrumb('info', 'default', 'http', 'GET ' . $address, ['url' => $address, 'status' => 200]),
        ]);

        $scrubbed = Scrubber::scrub($event);

        $request = $scrubbed->getRequest();
        self::assertTrue('https://app.example/blocks/prihlaseni?kod=<redacted>' === $request['url']);
        self::assertTrue('kod=<redacted>' === $request['query_string']);
        self::assertTrue(['Referer' => ['https://app.example/blocks/prihlaseni?kod=<redacted>'], 'Accept' => ['text/html']] === $request['headers']);
        $breadcrumb = $scrubbed->getBreadcrumbs()[0];
        self::assertTrue('GET https://app.example/blocks/prihlaseni?kod=<redacted>' === $breadcrumb->getMessage());
        self::assertTrue(['url' => 'https://app.example/blocks/prihlaseni?kod=<redacted>', 'status' => 200] === $breadcrumb->getMetadata());
        self::assertFalse(str_contains(print_r($scrubbed, true), $token));

        foreach ([['kod' => $token], 'kod=' . $token] as $body) {
            $event = Event::createEvent();
            $event->setRequest(['url' => 'https://app.example/blocks/prihlaseni', 'method' => 'POST', 'data' => $body]);
            self::assertTrue(Scrubber::LOGIN_REDACTED === Scrubber::scrub($event)->getRequest()['data']);
        }
    }

    /** @return iterable<string, array{string, string}> a query with the token in place of {T}, and what is left of it */
    public static function alteredSpellings(): iterable
    {
        yield 'an array' => ['kod[]={T}&page=2', 'kod[]=<redacted>&page=2'];
        yield 'a keyed array' => ['kod[a][b]={T}', 'kod[a][b]=<redacted>'];
        yield 'encoded brackets' => ['kod%5B%5D={T}', 'kod%5B%5D=<redacted>'];
        yield 'an encoded letter' => ['%6Bod={T}&page=2', '%6Bod=<redacted>&page=2'];
        yield 'every letter encoded, twice' => ['%256b%256F%2564={T}', '%256b%256F%2564=<redacted>'];
        yield 'upper case' => ['page=2&KOD={T}', 'page=2&KOD=<redacted>'];
        yield 'mixed case' => ['Kod={T}', 'Kod=<redacted>'];
        yield 'a space PHP drops' => ['%20kod={T}', '%20kod=<redacted>'];
        yield 'a plus PHP drops' => ['+kod={T}', '+kod=<redacted>'];
        yield 'nested in another name' => ['a[kod]={T}', 'a[kod]=<redacted>'];
        yield 'nested in an address' => ['next=%2Fblocks%2Fprihlaseni%3Fkod%3D{T}&page=2', 'next=<redacted>&page=2'];
        yield 'nested, encoded twice' => ['next=%252Fprihlaseni%253FKod%253D{T}', 'next=<redacted>'];
        yield 'the equals sign encoded' => ['kod%3D{T}', '<redacted>'];
        yield 'the admin token' => ['Token[]={T}', 'Token[]=<redacted>'];
        yield 'another parameter' => ['kody=2&pokod[]=3&next=%2Fblocks%2Fprogramy%3Fden%3D20270520', 'kody=2&pokod[]=3&next=%2Fblocks%2Fprogramy%3Fden%3D20270520'];
    }

    #[DataProvider('alteredSpellings')]
    public function testAnAlteredSpellingOfASecretIsScrubbedToo(string $query, string $left): void
    {
        $query = str_replace('{T}', str_repeat('ab12', 16), $query);
        $url = 'https://app.example/blocks/prihlaseni?' . $query;
        $event = Event::createEvent();
        $event->setTransaction('GET ' . $url);
        $event->setRequest(['url' => $url, 'method' => 'GET', 'query_string' => $query, 'headers' => ['Referer' => [$url]]]);

        $scrubbed = Scrubber::scrub($event);

        $request = $scrubbed->getRequest();
        self::assertTrue($left === $request['query_string'], 'the query is not ' . $left);
        self::assertTrue('https://app.example/blocks/prihlaseni?' . $left === $request['url'], 'the address');
        self::assertFalse(str_contains(print_r($scrubbed, true), str_repeat('ab12', 16)));
    }

    /** @return iterable<string, array{string, mixed}> the address and the body of a login's POST */
    public static function alteredLogins(): iterable
    {
        $token = str_repeat('ab12', 16);
        yield 'another case' => ['/blocks/PRIHLASENI', ['x' => $token]];
        yield 'an encoded letter' => ['/blocks/%70rihlaseni', ['x' => $token]];
        yield 'a slash at the end' => ['/blocks/prihlaseni/', 'x=' . $token];
        yield 'encoded twice' => ['/blocks/%2570rihlaseni', 'x=' . $token];
        yield 'a longer path' => ['/blocks/prihlaseni/dal', ['x' => $token]];
        yield 'another path, a nested field' => ['/blocks/profil', ['form' => ['Kod' => [$token]]]];
        yield 'another path, an altered string' => ['/blocks/profil', 'a=1&%6bod[]=' . $token];
    }

    #[DataProvider('alteredLogins')]
    public function testAnAlteredLoginPostKeepsNoToken(string $path, mixed $data): void
    {
        $event = Event::createEvent();
        $event->setRequest(['url' => 'https://app.example' . $path, 'method' => 'POST', 'data' => $data]);

        self::assertFalse(str_contains(print_r(Scrubber::scrub($event), true), str_repeat('ab12', 16)));
    }

    public function testASubscribeBodyIsReplacedWhole(): void
    {
        $event = Event::createEvent();
        $event->setRequest([
            'url' => 'https://app.example/korbo26/push/subscribe',
            'method' => 'POST',
            'data' => ['endpoint' => 'https://fcm.googleapis.com/fcm/send/x', 'keys' => ['p256dh' => 'PK', 'auth' => 'AT']],
        ]);

        self::assertSame('<subscription redacted>', Scrubber::scrub($event)->getRequest()['data']);
    }

    public function testAnAdminSendBodyIsReplacedWhole(): void
    {
        $event = Event::createEvent();
        $event->setRequest([
            'url' => 'https://app.example/obrok27/admin/notify',
            'method' => 'POST',
            'data' => ['csrf' => str_repeat('a', 32), 'title' => 'Bourka', 'body' => 'Schovejte se', 'signature' => 'Jana Novakova', 'target' => ''],
        ]);

        self::assertSame('<admin form redacted>', Scrubber::scrub($event)->getRequest()['data']);
    }

    public function testAnAdminHideBodyIsReplacedWhole(): void
    {
        $event = Event::createEvent();
        $event->setRequest([
            'url' => 'https://app.example/obrok27/admin/notify/12/hidden',
            'method' => 'POST',
            'data' => ['csrf' => str_repeat('a', 32), 'hidden' => '1', 'signature' => 'Jana Novakova', 'page' => '1'],
        ]);

        self::assertSame('<admin form redacted>', Scrubber::scrub($event)->getRequest()['data']);
    }

    public function testAnAdminFormSentAsAStringIsReplacedWhole(): void
    {
        $event = Event::createEvent();
        $event->setRequest([
            'url' => 'https://app.example/obrok27/admin/notify?page=2',
            'method' => 'POST',
            'data' => 'csrf=abc&title=Bourka&signature=Jana',
        ]);

        self::assertSame('<admin form redacted>', Scrubber::scrub($event)->getRequest()['data']);
    }

    public function testAnInboxActionBodyIsReplacedWhole(): void
    {
        $event = Event::createEvent();
        $event->setRequest([
            'url' => 'https://app.example/obrok27/admin/inbox/3/delete',
            'method' => 'POST',
            'data' => ['csrf' => str_repeat('a', 32), 'signature' => 'Jana Novakova', 'page' => '1', 'inbox' => '2'],
        ]);

        self::assertSame('<admin form redacted>', Scrubber::scrub($event)->getRequest()['data']);
    }

    public function testAParticipantMessageBodyIsReplacedWhole(): void
    {
        $event = Event::createEvent();
        $event->setRequest([
            'url' => 'https://app.example/obrok27/nastenka/zpravy',
            'method' => 'POST',
            'data' => ['kind' => 'help', 'body' => 'Ztratil jsem spacak', 'contact' => '777 123 456'],
        ]);

        self::assertSame('<message redacted>', Scrubber::scrub($event)->getRequest()['data']);
    }

    public function testAParticipantMessageSentAsAStringIsReplacedWhole(): void
    {
        $event = Event::createEvent();
        $event->setRequest([
            'url' => 'https://app.example/obrok27/nastenka/zpravy',
            'method' => 'POST',
            'data' => 'kind=help&body=Ztratil+jsem+spacak&contact=777123456',
        ]);

        self::assertSame('<message redacted>', Scrubber::scrub($event)->getRequest()['data']);
    }

    public function testAnUnrelatedRouteKeepsItsNonSensitiveFields(): void
    {
        $event = Event::createEvent();
        $event->setRequest([
            'url' => 'https://app.example/obrok27/profil/propojit',
            'method' => 'POST',
            'data' => ['token' => 'abc', 'return' => 'programy', 'code' => '483291'],
        ]);

        self::assertSame(['token' => '<redacted>', 'return' => 'programy', 'code' => '483291'], Scrubber::scrub($event)->getRequest()['data']);
    }

    public function testAnEventWithNoSecretIsReturnedUnchanged(): void
    {
        $request = [
            'url' => 'https://app.example/korbo26/programy',
            'method' => 'GET',
            'query_string' => 'page=2',
            'data' => ['return' => 'programy'],
            'headers' => ['Accept' => ['text/html']],
        ];
        $event = Event::createEvent();
        $event->setTransaction('GET /programy');
        $event->setRequest($request);

        $scrubbed = Scrubber::scrub($event);

        self::assertSame($request, $scrubbed->getRequest());
        self::assertSame('GET /programy', $scrubbed->getTransaction());
        self::assertNull($scrubbed->getMessage());
    }

    public function testATokenThatIsOnlyASuffixOfAnotherParameterIsKept(): void
    {
        $event = Event::createEvent();
        $event->setRequest(['url' => 'https://app.example/x?csrftoken=1&token=2', 'query_string' => 'csrftoken=1&token=2']);

        $request = Scrubber::scrub($event)->getRequest();

        self::assertSame('https://app.example/x?csrftoken=1&token=<redacted>', $request['url']);
        self::assertSame('csrftoken=1&token=<redacted>', $request['query_string']);
    }

    /**
     * A token or a device code is a plain string argument, and where the host leaves
     * zend.exception_ignore_args off a frame's vars carry it: every frame loses its vars,
     * the event's own stack trace and every exception's alike.
     */
    public function testEveryStackFrameLosesItsVars(): void
    {
        $frame = static fn(): \Sentry\Frame => new \Sentry\Frame('getParticipant', 'src/Program/KissjProgramProvider.php', 42, vars: ['sessionToken' => 'secret-token', 'deviceCode' => 'secret-code']);
        $exceptionFrames = [$frame(), $frame()];
        $eventFrames = [$frame()];
        $event = Event::createEvent();
        $event->setExceptions([new \Sentry\ExceptionDataBag(new \RuntimeException('kissj down'), new \Sentry\Stacktrace($exceptionFrames))]);
        $event->setStacktrace(new \Sentry\Stacktrace($eventFrames));

        $scrubbed = Scrubber::scrub($event);

        foreach ($scrubbed->getExceptions()[0]->getStacktrace()->getFrames() as $kept) {
            self::assertSame([], $kept->getVars());
        }
        self::assertSame([], $scrubbed->getStacktrace()->getFrames()[0]->getVars());
        self::assertSame('getParticipant', $scrubbed->getStacktrace()->getFrames()[0]->getFunctionName(), 'only the vars go');
    }
}
