<?php
declare(strict_types=1);

/**
 * Starterpakete für die Dokumentenablage. Nichts davon ist fest: Alles lässt sich in der App ändern.
 * Kategorien: [Name, Standard-Vertraulichkeit, [Unterkategorien]]
 */
function dms_presets(): array
{
    $common = [
        ['Korrespondenz', 2, ['Eingang', 'Ausgang', 'E-Mail']],
        ['Verträge', 3, ['Kunden', 'Lieferanten', 'Miete und Leasing', 'Versicherung', 'Dienstleister', 'Geheimhaltung (NDA)']],
        ['Rechnungen und Belege', 2, ['Eingang', 'Ausgang', 'Spesen']],
        ['Behörden und Bescheide', 3, []],
        ['Personal', 4, ['Bewerbungen', 'Verträge', 'Zeugnisse', 'Abmahnungen']],
        ['Protokolle und Beschlüsse', 2, []],
        ['Richtlinien und Vorlagen', 1, []],
        ['Zertifikate und Genehmigungen', 2, []],
        ['Finanzen und Steuern', 3, ['Jahresabschluss', 'Steuern', 'Bank']],
        ['Sonstiges', 2, []],
    ];
    return [
        'mittelstand' => [
            'label' => 'Mittelstand',
            'departments' => ['Geschäftsführung', 'Personal', 'Finanzen und Buchhaltung', 'Vertrieb', 'Einkauf', 'Recht und Compliance',
                'IT', 'Betrieb und Produktion', 'Marketing', 'Kundenservice', 'Verwaltung'],
            'categories' => $common,
        ],
        'kanzlei' => [
            'label' => 'Kanzlei',
            'departments' => ['Geschäftsleitung', 'Mandate', 'Sekretariat', 'Buchhaltung', 'Personal', 'IT und Datenschutz'],
            'categories' => array_merge($common, [
                ['Mandatsunterlagen', 3, ['Schriftsätze', 'Korrespondenz Mandant', 'Vollmachten', 'Gerichtliche Entscheidungen']],
            ]),
        ],
        'leer' => ['label' => 'Leer starten', 'departments' => [], 'categories' => []],
    ];
}

/** Legt fehlende Bereiche und Kategorien an (idempotent). Liefert die Anzahl neu angelegter Einträge. */
function dms_apply_preset(PDO $pdo, string $key): array
{
    $presets = dms_presets();
    if (!isset($presets[$key])) {
        json_response(['success' => false, 'message' => 'Unbekanntes Starterpaket'], 404);
    }
    $p = $presets[$key];
    $newDeps = 0;
    $newCats = 0;

    $pdo->beginTransaction();
    $order = (int)$pdo->query('SELECT COALESCE(MAX(sort_order), 0) FROM departments')->fetchColumn();
    foreach ($p['departments'] as $name) {
        $s = $pdo->prepare('SELECT id FROM departments WHERE name = ?');
        $s->execute([$name]);
        if ($s->fetchColumn() === false) {
            $pdo->prepare('INSERT INTO departments (name, sort_order) VALUES (?, ?)')->execute([$name, ++$order]);
            $newDeps++;
        }
    }
    $find = $pdo->prepare('SELECT id FROM categories WHERE name = ? AND department_id IS NULL AND ((? IS NULL AND parent_id IS NULL) OR parent_id = ?)');
    $ins = $pdo->prepare('INSERT INTO categories (parent_id, name, sort_order, default_confidentiality) VALUES (?, ?, ?, ?)');
    $sort = 0;
    foreach ($p['categories'] as [$name, $conf, $children]) {
        $find->execute([$name, null, null]);
        $pid = $find->fetchColumn();
        if ($pid === false) {
            $ins->execute([null, $name, ++$sort, $conf]);
            $pid = (int)$pdo->lastInsertId();
            $newCats++;
        }
        $cs = 0;
        foreach ($children as $child) {
            $find->execute([$child, (int)$pid, (int)$pid]);
            if ($find->fetchColumn() === false) {
                $ins->execute([(int)$pid, $child, ++$cs, $conf]);
                $newCats++;
            }
        }
    }
    $pdo->commit();
    return ['departments' => $newDeps, 'categories' => $newCats];
}
