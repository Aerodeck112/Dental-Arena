<?php
/**
 * December 2026: the clinic keeps a sealed pouch valid for 60 days, not 180. A saved setting still
 * at the old 180 days goes to 60; another number chosen by the clinic stays as it is. Pouches
 * already sterilized keep the expiry day printed on their label.
 */
declare(strict_types=1);

$st = $pdo->prepare('SELECT v FROM settings WHERE k = ?');
$st->execute(['sterilizare']);
$raw = $st->fetchColumn();
$saved = is_string($raw) ? json_decode($raw, true) : null;
if (is_array($saved) && (int) ($saved['days'] ?? 180) === 180) {
    $saved['days'] = 60;
    $pdo->prepare('UPDATE settings SET v = ? WHERE k = ?')->execute([json_encode($saved, JSON_UNESCAPED_UNICODE), 'sterilizare']);
}
