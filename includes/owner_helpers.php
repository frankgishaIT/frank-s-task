<?php
/**
 * NEW FILE: includes/owner_helpers.php — the BUSINESS OWNER (spec: Joe H. Patrick).
 * The owner does not need someone else to approve what they initiate (their own leave, an incentive or a recovery
 * they proposed, …). Normal approval workflows stay unchanged for everyone else, and every owner-initiated action
 * is still recorded in the module's audit trail, marked "owner – no self-approval required".
 *
 * Who is the owner: set in Roles & Permissions → Business owner (modules/access/owner.php). Until it is set there,
 * the active Administrator account named "Joe H. Patrick" (dots, spaces and case ignored) is the owner.
 */
function owner_ensure(mysqli $conn): void
{
    static $done = false;
    if ($done) { return; }
    $done = true;
    mysqli_query($conn, 'CREATE TABLE IF NOT EXISTS rm_owners (user_id INT(11) NOT NULL, set_by INT(11) NULL, set_at DATETIME NOT NULL, PRIMARY KEY (user_id)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4');
}

function owner_norm(string $n): string { return preg_replace('/[^a-z]/', '', strtolower($n)); }

/** Owner user ids (configured, otherwise the active Administrator named Joe H. Patrick). */
function owner_ids(mysqli $conn): array
{
    static $cache = null;
    if ($cache !== null) { return $cache; }
    try {
        owner_ensure($conn);
        $ids = array_map('intval', array_column(mysqli_fetch_all(mysqli_query($conn, 'SELECT o.user_id FROM rm_owners o JOIN users u ON u.id = o.user_id WHERE u.is_active = 1'), MYSQLI_ASSOC), 'user_id'));
        if (!$ids) {
            foreach (mysqli_fetch_all(mysqli_query($conn, "SELECT id, names FROM users WHERE is_active = 1 AND role = 'Admin'"), MYSQLI_ASSOC) as $u) {
                if (owner_norm((string) $u['names']) === 'joehpatrick') { $ids[] = (int) $u['id']; }
            }
        }
        return $cache = $ids;
    } catch (Throwable $e) { error_log('owner_ids: ' . $e->getMessage()); return $cache = []; }
}

function is_owner(mysqli $conn, ?int $userId = null): bool
{
    $u = $userId ?? (isset($_SESSION['user_id']) ? (int) $_SESSION['user_id'] : 0);
    return $u > 0 && in_array($u, owner_ids($conn), true);
}

const OWNER_NOTE = 'owner – no self-approval required';