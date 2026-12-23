<?php

declare(strict_types=1);

namespace App\Storage;

/**
 * Brings a database to VERSION, one numbered step at a time, recording progress in
 * PRAGMA user_version. Each step runs in its own BEGIN IMMEDIATE transaction: the write
 * lock is taken first, so a second worker starting the same step waits (busy_timeout),
 * then re-reads the version and skips a step somebody else already finished. A step
 * that fails rolls back whole and leaves the version where it was; the next request
 * tries again.
 *
 * Append new steps; never edit one that has shipped.
 */
final class Migrator
{
    /** step number => method; the highest number is VERSION */
    private const array STEPS = [
        1 => 'step1',
        2 => 'step2',
        3 => 'step3',
        4 => 'step4',
        5 => 'step5',
    ];

    public const int VERSION = 5;

    public function migrate(\PDO $pdo): void
    {
        // A file ahead of the code holds tables this code does not know: refuse it rather than
        // take it for current. A file from before the first steps were collapsed into one is at
        // version 5 as well and passes for current: none was ever in production, and one on a
        // developer's machine has to be deleted by hand.
        $found = self::version($pdo);
        if ($found > self::VERSION) {
            throw new \RuntimeException(sprintf(
                'The push database is at schema version %d, but this code expects version %d; remove or replace the file',
                $found,
                self::VERSION,
            ));
        }
        foreach (self::STEPS as $number => $method) {
            if (self::version($pdo) >= $number) {
                continue;
            }
            $pdo->exec('BEGIN IMMEDIATE');
            try {
                if (self::version($pdo) < $number) {
                    $this->{$method}($pdo);
                    $pdo->exec('PRAGMA user_version = ' . $number);
                }
                $pdo->exec('COMMIT');
            } catch (\Throwable $e) {
                try {
                    $pdo->exec('ROLLBACK');
                } catch (\PDOException) {
                    // SQLite may already have rolled back on its own (disk full, I/O error)
                }
                throw $e;
            }
        }
    }

    /**
     * Read anew on every call: the migration re-reads it under the write lock, after
     * another worker may have moved it.
     *
     * @phpstan-impure
     */
    public static function version(\PDO $pdo): int
    {
        $statement = $pdo->query('PRAGMA user_version');
        // PDO throws on a failed query unless told otherwise (ERRMODE_EXCEPTION, PHP 8's
        // default, and the one Database::open() sets), so false never comes back
        \assert($statement instanceof \PDOStatement);

        return Row::toInt($statement->fetchColumn());
    }

    /**
     * The schema as it first shipped: the push subscriptions (each with the participant id of the
     * session that saved it, and WebPushSender's strike count), the message log (counts NULL
     * until the send returns, so a message is on the list even if the send dies), and the two
     * per-(event, address) counters, Push\SubscribeThrottle's and Auth\PairingThrottle's.
     */
    private function step1(\PDO $pdo): void
    {
        $pdo->exec(self::subscriptionsTable());
        $pdo->exec(self::messagesTable());
        $pdo->exec('CREATE TABLE subscribe_attempts (event TEXT NOT NULL, ip TEXT NOT NULL, attempted_at TEXT NOT NULL)');
        $pdo->exec('CREATE INDEX subscribe_attempts_lookup ON subscribe_attempts (event, ip, attempted_at)');
        $pdo->exec('CREATE TABLE pairing_attempts (event TEXT NOT NULL, ip TEXT NOT NULL, attempted_at TEXT NOT NULL)');
        $pdo->exec('CREATE INDEX pairing_attempts_lookup ON pairing_attempts (event, ip, attempted_at)');
    }

    /**
     * The participants' messages to the organisers (Inbox\InboxRepository), with one index for
     * the admin list and one for the per-sender throttle and repeat check.
     */
    private function step2(\PDO $pdo): void
    {
        $pdo->exec('CREATE TABLE inbox_messages (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            event TEXT NOT NULL,
            sent_at TEXT NOT NULL,
            participant_id INTEGER NOT NULL,
            nickname TEXT NULL,
            kind TEXT NOT NULL,
            body TEXT NOT NULL,
            contact TEXT NULL,
            handled INTEGER NOT NULL DEFAULT 0,
            handled_at TEXT NULL,
            handled_by TEXT NULL
        )');
        $pdo->exec('CREATE INDEX inbox_messages_list ON inbox_messages (event, handled, sent_at)');
        $pdo->exec('CREATE INDEX inbox_messages_sender ON inbox_messages (event, participant_id, sent_at)');
    }

    /**
     * The kissj role code a message was sent to (MessageRepository), NULL for everyone and for
     * a programme, and for every message logged before this step.
     */
    private function step3(\PDO $pdo): void
    {
        $pdo->exec('ALTER TABLE messages ADD COLUMN role TEXT NULL');
    }

    /**
     * The kissj subcamp code a message was sent to (MessageRepository), NULL for everyone, a
     * role and a programme, and for every message logged before this step.
     */
    private function step4(\PDO $pdo): void
    {
        $pdo->exec('ALTER TABLE messages ADD COLUMN subcamp TEXT NULL');
    }

    /**
     * What a reminder asks its readers for (MessageRepository): `programmes` or `deal:<slug>`,
     * NULL for every other message and for every one logged before this step.
     */
    private function step5(\PDO $pdo): void
    {
        $pdo->exec('ALTER TABLE messages ADD COLUMN pending TEXT NULL');
    }

    private static function messagesTable(): string
    {
        return 'CREATE TABLE messages (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            event TEXT NOT NULL,
            sent_at TEXT NOT NULL,
            programme_id INTEGER NULL,
            target_label TEXT NOT NULL,
            title TEXT NOT NULL,
            body TEXT NOT NULL,
            signature TEXT NOT NULL,
            sent INTEGER NULL,
            removed INTEGER NULL,
            failed INTEGER NULL,
            unreached INTEGER NULL,
            hidden INTEGER NOT NULL DEFAULT 0,
            toggled_at TEXT NULL,
            toggled_by TEXT NULL
        )';
    }

    private static function subscriptionsTable(): string
    {
        return 'CREATE TABLE subscriptions (
            event      TEXT NOT NULL,
            endpoint   TEXT NOT NULL,
            public_key TEXT NOT NULL,
            auth_token TEXT NOT NULL,
            created_at TEXT NOT NULL,
            participant_id INTEGER NULL,
            failures   INTEGER NOT NULL DEFAULT 0,
            PRIMARY KEY (event, endpoint)
        ) WITHOUT ROWID';
    }
}
