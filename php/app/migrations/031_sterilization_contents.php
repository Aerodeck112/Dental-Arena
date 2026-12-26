<?php
/**
 * November 2026: the clinic's own list of what goes into a sterilization pouch (Sterilizare →
 * Setări → „Conținuturile obișnuite”), as the clinic asked; it replaces the first, general one.
 * The rest of the sterilization settings (autoclaves, programs, validity, label) stay as they are.
 */
declare(strict_types=1);

$contents = "Set consultație\nSet consultație simplu\nInstrument chirurgie\nInstrument implanto\nTrusă implanto\nTrusă chirurgie\nClemă digă\nAnsă\nFreze\nFreză os\nFreză pivot\nAce endo\nClește extracție\nElevator\nComprese sterile\nLingura Black\nSondă paro\nSeringă anestezie\nFoarfecă\nPiesă dreaptă\nPiesă implanto\nChiuretă\nSistem digă\nCiocănitoare\nMatrici\nInstrument consult\nBont scanare";
$st = $pdo->prepare('SELECT v FROM settings WHERE k = ?');
$st->execute(['sterilizare']);
$raw = $st->fetchColumn();
$saved = is_string($raw) ? json_decode($raw, true) : null;
$saved = is_array($saved) ? $saved : [];
$saved['contents'] = $contents;
$pdo->prepare('INSERT INTO settings (k, v) VALUES (?, ?) ON DUPLICATE KEY UPDATE v = VALUES(v)')->execute(['sterilizare', json_encode($saved, JSON_UNESCAPED_UNICODE)]);
