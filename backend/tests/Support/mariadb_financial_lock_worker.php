<?php

$mode = $argv[1] ?? '';
$restaurantId = filter_var($argv[2] ?? null, FILTER_VALIDATE_INT);
$userId = filter_var($argv[3] ?? null, FILTER_VALIDATE_INT);
$marker = $argv[4] ?? '';
if (!in_array($mode, ['deactivate', 'rotate-pin'], true)
    || !$restaurantId || !$userId || $marker === '') {
    fwrite(STDERR, "invalid test worker arguments\n");
    exit(2);
}

try {
    $pdo = new PDO(
        'mysql:host=127.0.0.1;port=3306;dbname=restoflow_v3_integration_test;charset=utf8mb4',
        getenv('DB_USERNAME') ?: '', getenv('DB_PASSWORD') ?: '',
        [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]
    );
    $pdo->beginTransaction();
    file_put_contents($marker, 'started');
    $lock = $pdo->prepare('SELECT id FROM restaurants WHERE id = ? FOR UPDATE');
    $lock->execute([$restaurantId]);
    $lock = $pdo->prepare('SELECT id FROM users WHERE id = ? FOR UPDATE');
    $lock->execute([$userId]);
    if ($mode === 'deactivate') {
        $statement = $pdo->prepare('UPDATE users SET is_active = 0, approval_pin_hash = NULL WHERE id = ?');
        $statement->execute([$userId]);
    } else {
        $hash = password_hash('739152', PASSWORD_BCRYPT);
        $statement = $pdo->prepare('UPDATE users SET approval_pin_hash = ? WHERE id = ?');
        $statement->execute([$hash, $userId]);
    }
    $pdo->commit();
    fwrite(STDOUT, "updated\n");
} catch (Throwable $exception) {
    if (isset($pdo) && $pdo->inTransaction()) $pdo->rollBack();
    fwrite(STDERR, 'worker failed: '.$exception->getMessage()."\n");
    exit(1);
}
