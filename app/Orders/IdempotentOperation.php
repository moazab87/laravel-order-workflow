<?php

namespace App\Orders;

use Closure;
use Illuminate\Database\Connection;
use Illuminate\Database\DatabaseManager;

final class IdempotentOperation
{
    public function __construct(private readonly DatabaseManager $database) {}

    /** @param Closure(Connection): array $action */
    public function run(string $key, array $intent, Closure $action): array
    {
        $keyHash = hash('sha256', $key);
        $fingerprint = hash('sha256', json_encode($intent, JSON_THROW_ON_ERROR));
        $db = $this->database->connection();

        return $db->transaction(function () use ($db, $keyHash, $fingerprint, $action): array {
            // Claim the unique key before reading it. Contenders wait for the owner's transaction.
            $db->table('order_operations')->upsert(
                ['key_hash' => $keyHash, 'fingerprint' => $fingerprint],
                ['key_hash'],
                ['key_hash'],
            );

            $operation = $db->table('order_operations')->where('key_hash', $keyHash);
            $record = $operation->lockForUpdate()->first();

            if ($record->fingerprint !== $fingerprint) {
                throw new WorkflowException('idempotency_conflict', 409, 'This key already belongs to a different order operation.');
            }

            if ($record->response !== null) {
                return json_decode($record->response, true, flags: JSON_THROW_ON_ERROR);
            }

            $result = $action($db);
            $operation->update(['response' => json_encode($result, JSON_THROW_ON_ERROR)]);

            return $result;
        }, 3);
    }
}
