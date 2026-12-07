<?php

declare(strict_types=1);

namespace Backlane;

use RuntimeException;
use Throwable;
use wpdb;

final readonly class DatabaseStore implements Store
{
    public const int PRUNE_BATCH = 500;
    private const int INSERT_CHUNK = 100;

    public function __construct(private wpdb $db)
    {
    }

    public function table(): string
    {
        return $this->db->prefix . 'backlane_jobs';
    }

    public function insert(string $type, string $queue, string $payload, int $availableAt, int $maxAttempts): int
    {
        $this->query($this->prepare(
            'INSERT INTO %i (type, queue, payload, status, attempts, max_attempts, available_at, created_at)
             VALUES (%s, %s, %s, %s, 0, %d, %d, %d)',
            $this->table(),
            $type,
            $queue,
            $payload,
            'pending',
            $maxAttempts,
            $availableAt,
            time(),
        ));

        return (int) $this->db->insert_id;
    }

    /** @param non-empty-list<string> $payloads */
    public function insertMany(string $type, string $queue, array $payloads, int $availableAt, int $maxAttempts): int
    {
        $created = time();

        // Chunks stay well below max_allowed_packet; the transaction keeps the batch atomic.
        $this->query('START TRANSACTION');
        try {
            foreach (array_chunk($payloads, self::INSERT_CHUNK) as $chunk) {
                $args = [];
                foreach ($chunk as $payload) {
                    array_push($args, $type, $queue, $payload, 'pending', $maxAttempts, $availableAt, $created);
                }
                $rows = implode(', ', array_fill(0, count($chunk), '(%s, %s, %s, %s, 0, %d, %d, %d)'));
                $this->query($this->prepare(
                    'INSERT INTO %i (type, queue, payload, status, attempts, max_attempts, available_at, created_at)
                     VALUES ' . $rows,
                    $this->table(),
                    ...$args,
                ));
            }
            $this->query('COMMIT');
        } catch (Throwable $exception) {
            $this->db->query('ROLLBACK');
            throw $exception;
        }

        return count($payloads);
    }

    public function claim(string $queue, int $now, int $leaseSeconds): ?Job
    {
        $token = bin2hex(random_bytes(16));

        // Claim and increment in one statement; a SELECT followed by UPDATE races.
        $changed = $this->query($this->prepare(
            "UPDATE %i SET status = 'running', token = %s, lease_until = %d, attempts = attempts + 1
             WHERE status = 'pending' AND queue = %s AND available_at <= %d
             ORDER BY available_at, id LIMIT 1",
            $this->table(),
            $token,
            $now + $leaseSeconds,
            $queue,
            $now,
        ));

        if ($changed === 0) {
            return null;
        }

        $row = $this->db->get_row(
            $this->prepare('SELECT * FROM %i WHERE token = %s', $this->table(), $token),
            ARRAY_A,
        );
        if (!is_array($row)) {
            throw new RuntimeException('Unable to read claimed job.');
        }

        return new Job(
            (int) $row['id'],
            (string) $row['type'],
            (string) $row['queue'],
            (string) $row['payload'],
            (int) $row['attempts'],
            (int) $row['max_attempts'],
            $token,
        );
    }

    public function complete(Job $job, int $now): bool
    {
        return $this->query($this->prepare(
            "UPDATE %i SET status = 'completed', finished_at = %d, token = NULL, lease_until = NULL
             WHERE id = %d AND token = %s AND status = 'running' AND lease_until > %d",
            $this->table(),
            $now,
            $job->id,
            $job->token,
            $now,
        )) === 1;
    }

    public function fail(Job $job, int $now, int $retryAt): bool
    {
        $terminal = $job->attempts >= $job->maxAttempts;

        return $this->query($this->prepare(
            "UPDATE %i SET status = %s, available_at = %d, finished_at = %d,
             token = NULL, lease_until = NULL, last_error = 'handler_failed'
             WHERE id = %d AND token = %s AND status = 'running' AND lease_until > %d",
            $this->table(),
            $terminal ? 'failed' : 'pending',
            $retryAt,
            $terminal ? $now : 0,
            $job->id,
            $job->token,
            $now,
        )) === 1;
    }

    public function recover(int $now): int
    {
        return $this->query($this->prepare(
            "UPDATE %i SET status = IF(attempts >= max_attempts, 'failed', 'pending'),
             finished_at = IF(attempts >= max_attempts, %d, 0), available_at = %d,
             token = NULL, lease_until = NULL, last_error = 'lease_expired'
             WHERE status = 'running' AND lease_until <= %d ORDER BY lease_until, id LIMIT 100",
            $this->table(),
            $now,
            $now,
            $now,
        ));
    }

    public function prune(int $before): int
    {
        return $this->query($this->prepare(
            "DELETE FROM %i WHERE status IN ('completed', 'failed') AND finished_at < %d
             ORDER BY finished_at, id LIMIT %d",
            $this->table(),
            $before,
            self::PRUNE_BATCH,
        ));
    }

    public function retry(int $id): bool
    {
        return $this->query($this->prepare(
            "UPDATE %i SET status = 'pending', attempts = 0, available_at = %d,
             finished_at = 0, last_error = NULL WHERE id = %d AND status = 'failed'",
            $this->table(),
            time(),
            $id,
        )) === 1;
    }

    /** @return list<array<string, mixed>> */
    public function recent(): array
    {
        $rows = $this->db->get_results(
            $this->prepare(
                'SELECT id, type, queue, status, attempts, max_attempts, available_at, last_error
                 FROM %i ORDER BY id DESC LIMIT 50',
                $this->table(),
            ),
            ARRAY_A,
        );

        if ($this->db->last_error !== '') {
            throw new RuntimeException('Unable to read queue.');
        }

        /** @var list<array<string, mixed>> $rows */
        return $rows;
    }

    /** @param literal-string $sql */
    private function prepare(string $sql, int|string ...$args): string
    {
        $prepared = $this->db->prepare($sql, ...$args);
        if ($prepared === null) {
            throw new RuntimeException('Unable to prepare queue query.');
        }
        return $prepared;
    }

    private function query(string $sql): int
    {
        $result = $this->db->query($sql);
        if ($result === false) {
            throw new RuntimeException('Queue database operation failed.');
        }

        return (int) $result;
    }
}
