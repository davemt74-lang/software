<?php
declare(strict_types=1);

namespace VP3\Ownership;

use DomainException;
use PDO;
use Throwable;

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}
require_once __DIR__.'/vp3-ownership-policy.php';

/**
 * Phase 1's isolated issuer. No checkout, application database, media, network,
 * signing or retail authority. Inputs stand for independently verified proofs.
 * References returned here must never be accepted by a production reader.
 */
final class Rehearsal
{
    private PDO $db;

    public function __construct(string $directory)
    {
        if (!is_dir($directory) || is_link($directory) || (fileperms($directory) & 0077)) {
            throw new DomainException('private_sandbox_required');
        }
        $file = realpath($directory).'/phase1-practice.sqlite';
        if (is_link($file) || file_exists($file) && !is_file($file)) {
            throw new DomainException('invalid_sandbox');
        }
        $this->db = new PDO('sqlite:'.$file, null, null, [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        ]);
        $this->db->exec('PRAGMA busy_timeout=5000');
        $this->db->exec('CREATE TABLE IF NOT EXISTS practice_units (
            dispatch TEXT PRIMARY KEY, unit TEXT UNIQUE NOT NULL, snapshot TEXT NOT NULL,
            billing TEXT NOT NULL, settlement TEXT NOT NULL, route TEXT NOT NULL,
            invite TEXT UNIQUE NOT NULL, declined INTEGER NOT NULL DEFAULT 0, payment TEXT NOT NULL,
            recipient TEXT, receipt TEXT UNIQUE, saved INTEGER NOT NULL DEFAULT 0
        )');
        $this->db->exec('CREATE TABLE IF NOT EXISTS practice_profiles (
            listener TEXT PRIMARY KEY, binding TEXT UNIQUE NOT NULL, account TEXT UNIQUE
        )');
        $this->db->exec('CREATE TABLE IF NOT EXISTS practice_players (
            listener TEXT NOT NULL, player TEXT NOT NULL, PRIMARY KEY(listener,player)
        )');
        $this->db->exec('CREATE TABLE IF NOT EXISTS practice_retired_invites (digest TEXT PRIMARY KEY)');
    }

    /** SQLite serializes the comparison and update even with two independent stores. */
    private function transaction(callable $work): mixed
    {
        $this->db->exec('BEGIN IMMEDIATE');
        try {
            $answer = $work();
            $this->db->exec('COMMIT');
            return $answer;
        } catch (Throwable $e) {
            $this->db->exec('ROLLBACK');
            throw $e;
        }
    }

    private function run(string $sql, array $params): \PDOStatement
    {
        $q = $this->db->prepare($sql);
        $q->execute($params);
        return $q;
    }

    private static function digest(string $purpose, array $fields): string
    {
        return hash('sha256', json_encode([$purpose, $fields], JSON_THROW_ON_ERROR));
    }

    private static function proof(mixed $value, string $purpose): string
    {
        if (!is_string($value) || preg_match('/\A[0-9a-f]{64}\z/', $value) !== 1) {
            throw new DomainException('independent_proof_required');
        }
        return self::digest($purpose, [$value]);
    }

    private function row(string $unit): array
    {
        $row = $this->run('SELECT * FROM practice_units WHERE unit=?', [$unit])->fetch();
        if (!$row) {
            throw new DomainException('unavailable');
        }
        return $row;
    }

    /** Freeze one line, including quantity and delivery, before acknowledging any reservation. */
    public function reserve(array $scope, array $grant, array $order, int $now): array
    {
        if (($scope['environment'] ?? null) !== 'test' || !Policy::authorized($scope, $grant, 'sell', $now)) {
            throw new DomainException('seller_not_approved');
        }
        $quantity = $order['quantity'] ?? null;
        if (($order['item_type'] ?? null) !== Policy::ITEM
            || !Policy::id($order['order'] ?? null) || !Policy::id($order['line'] ?? null)
            || !in_array($order['route'] ?? null, ['download','usb','qr'], true)
            || !is_int($quantity) || $quantity < 1 || $quantity > 1000
            || !is_int($order['amount'] ?? null) || $order['amount'] < 1
            || !is_string($order['currency'] ?? null) || !preg_match('/\A[A-Z]{3}\z/', $order['currency'])
            || !is_array($order['invitations'] ?? null) || !array_is_list($order['invitations'])
            || count($order['invitations']) !== $quantity) {
            throw new DomainException('invalid_line');
        }
        $billing = self::proof($order['billing'] ?? null, 'invoice');
        $settlement = self::proof($order['settlement'] ?? null, 'settlement');
        if ($order['settlement'] === $order['billing']) {
            throw new DomainException('separate_merchant_required');
        }
        $invites = [];
        foreach ($order['invitations'] as $proof) {
            if ($proof === $order['billing'] || $proof === $order['settlement']) {
                throw new DomainException('separate_recipient_required');
            }
            $invites[] = self::proof($proof, 'recipient');
        }
        if (count(array_unique($invites)) !== $quantity) {
            throw new DomainException('duplicate_invite');
        }
        ksort($scope);
        $snapshot = self::digest('reservation', [$scope, $order['amount'], $order['currency'],
            $order['route'], $quantity, $billing, $settlement, $invites]);
        $line = [$scope['environment'], $scope['store'], $scope['seller'], $order['order'], $order['line']];
        $route = $order['route'];
        return $this->transaction(function () use ($line, $invites, $snapshot, $billing, $settlement, $route) {
            $units = [];
            foreach ($invites as $index => $invite) {
                $key = self::digest('dispatch', [...$line, $index + 1]);
                $prior = $this->run('SELECT unit,snapshot FROM practice_units WHERE dispatch=?', [$key])->fetch();
                if ($prior) {
                    if (!hash_equals($prior['snapshot'], $snapshot)) {
                        throw new DomainException('changed_reservation');
                    }
                    $units[] = $prior['unit'];
                    continue;
                }
                // Never recycle an outstanding, redeemed or superseded invitation.
                if ($this->run('SELECT 1 FROM practice_units WHERE invite=? UNION ALL
                                SELECT 1 FROM practice_retired_invites WHERE digest=?', [$invite, $invite])->fetchColumn()) {
                    throw new DomainException('duplicate_invite');
                }
                $unit = bin2hex(random_bytes(16));
                $this->run('INSERT INTO practice_units (dispatch,unit,snapshot,billing,settlement,route,invite,payment)
                            VALUES (?,?,?,?,?,?,?,?)', [$key, $unit, $snapshot, $billing, $settlement, $route, $invite, 'reserved']);
                $units[] = $unit;
            }
            return $units;
        });
    }

    /** A trusted, reconciled billing event only. No payment code or payer identity grants playback. */
    public function reconcile(string $unit, string $settlement, string $state): void
    {
        $this->transaction(function () use ($unit, $settlement, $state) {
            $row = $this->row($unit);
            if (!hash_equals($row['settlement'], self::proof($settlement, 'settlement'))) {
                throw new DomainException('unavailable');
            }
            if ($row['payment'] === $state) {
                return;
            }
            $allowed = match ($row['payment']) {
                'reserved' => ['paid','cancelled','held'],
                'paid' => ['refunded','held'],
                'held' => ['refunded','cancelled'],
                default => [],
            };
            if (!in_array($state, $allowed, true)) {
                throw new DomainException('review_payment');
            }
            $this->run('UPDATE practice_units SET payment=? WHERE unit=?', [$state, $unit]);
        });
    }

    private static function requireBilling(array $row, string $billing): void
    {
        if (!hash_equals($row['billing'], self::proof($billing, 'invoice'))) {
            throw new DomainException('unavailable');
        }
    }

    public function invoice(string $unit, string $billing): array
    {
        $row = $this->row($unit);
        self::requireBilling($row, $billing);
        return ['item_type' => Policy::ITEM, 'payment' => $row['payment'], 'simulation' => true];
    }

    /** A recipient can decline an unused digital invitation. No physical stock changes here. */
    public function decline(string $unit, string $invite): void
    {
        $this->transaction(function () use ($unit, $invite) {
            $row = $this->row($unit);
            if ($row['route'] !== 'download' || $row['recipient'] !== null || $row['payment'] !== 'paid'
                || !hash_equals($row['invite'], self::proof($invite, 'recipient'))) {
                throw new DomainException('unavailable');
            }
            $this->run('UPDATE practice_units SET declined=1 WHERE unit=?', [$unit]);
        });
    }

    /** Hold and replace the invitation only. The issuer hands the new proof to the recipient privately. */
    public function replaceDeclined(string $unit, string $billing): string
    {
        return $this->transaction(function () use ($unit, $billing) {
            $row = $this->row($unit);
            self::requireBilling($row, $billing);
            if (!$row['declined'] || $row['recipient'] !== null || $row['payment'] !== 'paid'
                || $row['route'] !== 'download') {
                throw new DomainException('unavailable');
            }
            $invite = bin2hex(random_bytes(32));
            $this->run('INSERT INTO practice_retired_invites(digest) VALUES (?)', [$row['invite']]);
            $this->run('UPDATE practice_units SET declined=0,invite=? WHERE unit=?',
                [self::proof($invite,'recipient'),$unit]);
            return $invite;
        });
    }

    /** Verified guest invitation, local key proof and explicit confirmation are independent. */
    public function claim(string $unit, string $invite, array $profile, bool $confirmed): string
    {
        $proof = self::proof($invite, 'recipient');
        $owner = self::owner($profile);
        if (hash_equals($invite, $profile['proof'])) {
            throw new DomainException('independent_proof_required');
        }
        if (!$confirmed || ($profile['reopened'] ?? null) !== true) {
            throw new DomainException('prepare_local_profile');
        }
        return $this->transaction(function () use ($unit, $proof, $owner, $profile) {
            $row = $this->row($unit);
            if ($row['declined'] || !hash_equals($row['invite'], $proof)) {
                throw new DomainException('unavailable');
            }
            $this->bind($profile['listener'], $owner);
            if ($row['recipient'] === $owner) {
                return $row['receipt']; // Lost response after a successful one-time assignment.
            }
            if ($row['payment'] !== 'paid' || $row['recipient'] !== null) {
                throw new DomainException('unavailable');
            }
            $receipt = 'practice-'.bin2hex(random_bytes(16));
            $this->run('UPDATE practice_units SET recipient=?, receipt=? WHERE unit=?', [$owner, $receipt, $unit]);
            return $receipt;
        });
    }

    /** One local identity cannot register another five players under different proof. */
    private function bind(string $listener, string $owner): void
    {
        $this->run('INSERT OR IGNORE INTO practice_profiles(listener,binding) VALUES (?,?)', [$listener, $owner]);
        if ($this->run('SELECT binding FROM practice_profiles WHERE listener=?', [$listener])->fetchColumn() !== $owner) {
            throw new DomainException('unavailable');
        }
    }

    private static function owner(array $profile): string
    {
        if (!Policy::id($profile['listener'] ?? null) || !Policy::id($profile['credential'] ?? null)) {
            throw new DomainException('profile_required');
        }
        $proof = self::proof($profile['proof'] ?? null, 'verified_owner');
        return self::digest('listener', [$profile['listener'], $profile['credential'], $proof]);
    }

    /** Support remains scoped to the original recipient even after a refund, sale closure or disconnect. */
    public function resume(string $unit, array $profile, bool $saved = false): string
    {
        $owner = self::owner($profile);
        return $this->transaction(function () use ($unit, $owner, $saved) {
            $row = $this->row($unit);
            if ($row['recipient'] === null || !hash_equals($row['recipient'], $owner)) {
                throw new DomainException('unavailable');
            }
            if ($saved) {
                $this->run('UPDATE practice_units SET saved=1 WHERE unit=?', [$unit]);
            }
            return $row['receipt'];
        });
    }

    /** Both proofs and explicit consent are preconditions. Neither account nor email becomes a lookup for a unit. */
    public function accountLink(array $profile, string $accountProof, bool $consent, bool $link): void
    {
        $owner = self::owner($profile);
        $account = self::proof($accountProof, 'account');
        if (hash_equals($profile['proof'], $accountProof)) {
            throw new DomainException('independent_proof_required');
        }
        if (!$consent) {
            throw new DomainException('consent_required');
        }
        $this->transaction(function () use ($profile, $owner, $link, $account) {
            $this->bind($profile['listener'], $owner);
            $current = $this->run('SELECT account FROM practice_profiles WHERE binding=?', [$owner])->fetchColumn();
            if (($current !== null || !$link) && $current !== $account) {
                throw new DomainException('unavailable');
            }
            if ($link && $this->run('SELECT 1 FROM practice_profiles WHERE account=? AND binding<>?',
                [$account,$owner])->fetchColumn()) {
                throw new DomainException('unavailable');
            }
            $this->run('UPDATE practice_profiles SET account=? WHERE binding=?', [$link ? $account : null, $owner]);
        });
    }

    /** This is enrollment for connected services only. Play, import, restore and claim never call it. */
    public function enroll(array $profile, string $player, bool $consent, ?string $replace = null): int
    {
        if (!$consent || !Policy::id($player) || ($replace !== null && !Policy::id($replace))) {
            throw new DomainException('confirm_enrollment');
        }
        $owner = self::owner($profile);
        $listener = $profile['listener'];
        return $this->transaction(function () use ($listener, $owner, $player, $replace) {
            $this->bind($listener, $owner);
            $players = $this->run('SELECT player FROM practice_players WHERE listener=?', [$listener])->fetchAll(PDO::FETCH_COLUMN);
            if (in_array($player, $players, true)) {
                return count($players);
            }
            if ($replace !== null) {
                if (!in_array($replace, $players, true)) {
                    throw new DomainException('stale_replacement');
                }
                $this->run('DELETE FROM practice_players WHERE listener=? AND player=?', [$listener, $replace]);
            } elseif (count($players) >= Policy::CONNECTED_LIMIT) {
                throw new DomainException('connected_limit');
            }
            $this->run('INSERT INTO practice_players (listener,player) VALUES (?,?)', [$listener,$player]);
            return count($players) + (int)($replace === null);
        });
    }
}
