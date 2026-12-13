<?php

namespace App\Tests\Pages;

use App\Tests\DemoDatabase;
use App\Tests\PageAssertions;
use Monolog\Handler\TestHandler;
use Monolog\LogRecord;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * The access log of the viewer and of the export (viewer.access_log): who read or exported the audit trail, in the
 * "auditor" channel (config/packages/monolog.yaml).
 */
final class AccessLogTest extends WebTestCase
{
    use DemoDatabase;
    use PageAssertions;

    public function testReadingTheAuditTrailIsLoggedToTheAuditorChannel(): void
    {
        $client = self::signedInClient(email: 'reader@example.com');

        // the log handler of the tests is reset after each request: read it after each one
        $client->request('GET', '/audit');
        self::assertSame([['Audit viewer request: dh_auditor_list_audits', 'reader@example.com', 200]], self::accessLog());
        $client->request('GET', '/audit/export?format=csv');
        self::assertSame([['Audit viewer request: dh_auditor_export', 'reader@example.com', 200]], self::accessLog());
    }

    public function testARefusedReadIsLoggedToo(): void
    {
        $client = self::createClient();

        $client->request('GET', '/audit');

        self::assertResponseRedirects('/login');
        self::assertSame([['Audit viewer request: dh_auditor_list_audits', null, 302]], self::accessLog());
    }

    public function testTheIpAddressIsLoggedAnonymized(): void
    {
        $client = self::signedInClient();

        $client->request('GET', '/audit', server: ['REMOTE_ADDR' => '192.168.1.42']);

        self::assertSame('192.168.1.0', self::handler()->getRecords()[0]->context['ip'] ?? null);
    }

    /**
     * @return list<array{string, ?string, ?int}> message, user and status of each line
     */
    private static function accessLog(): array
    {
        return array_map(static fn (LogRecord $record): array => [$record->message, $record->context['user'] ?? null, $record->context['status'] ?? null], self::handler()->getRecords());
    }

    private static function handler(): TestHandler
    {
        $handler = self::getContainer()->get('monolog.handler.audit_access');
        self::assertInstanceOf(TestHandler::class, $handler);

        return $handler;
    }
}
