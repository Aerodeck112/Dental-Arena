<?php
/**
 * December 2026: the clinic's people were signed out after an hour without a click (a doctor at a
 * long intervention, the reception between patients). The sign-out after inactivity goes to 8
 * hours (a working day); a rule set to something else than the first hour stays as it is.
 */
declare(strict_types=1);

$st = $pdo->prepare('SELECT v FROM settings WHERE k = ?');
$st->execute(['securitate']);
$raw = $st->fetchColumn();
$saved = is_string($raw) ? json_decode($raw, true) : null;
if (is_array($saved) && (int) ($saved['inactivitate_minute'] ?? 60) === 60) {
    $saved['inactivitate_minute'] = 480;
    $pdo->prepare('UPDATE settings SET v = ? WHERE k = ?')->execute([json_encode($saved, JSON_UNESCAPED_UNICODE), 'securitate']);
}
