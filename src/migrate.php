<?php
declare(strict_types=1);

/**
 * Führt database/schema.sql aus und lädt database/seed.sql einmalig (idempotent).
 */
function sfv_run_sql_file(PDO $pdo, string $filePath): int
{
    if (!is_file($filePath)) {
        throw new RuntimeException('SQL-Datei nicht gefunden: ' . basename($filePath));
    }

    $sql = (string) file_get_contents($filePath);
    // Kommentarzeilen entfernen (--)
    $sql = (string) preg_replace('/^\s*--.*$/m', '', $sql);

    $statements = array_filter(
        array_map('trim', explode(';', $sql)),
        static fn(string $s): bool => $s !== ''
    );

    $count = 0;
    foreach ($statements as $statement) {
        $pdo->exec($statement);
        $count++;
    }

    return $count;
}

function sfv_run_migrations(PDO $pdo, string $sqlDir): array
{
    $schemaStatements = sfv_run_sql_file($pdo, rtrim($sqlDir, '/\\') . '/schema.sql');

    // Prüfen, ob schon Kampagnen vorhanden sind (idempotentes Seeding)
    $existingCampaigns = (int) $pdo->query('SELECT COUNT(*) FROM campaigns')->fetchColumn();
    $seedStatements = 0;
    $seeded = false;

    if ($existingCampaigns === 0 && is_file(rtrim($sqlDir, '/\\') . '/seed.sql')) {
        $seedStatements = sfv_run_sql_file($pdo, rtrim($sqlDir, '/\\') . '/seed.sql');
        $seeded = true;
    }

    $tables = $pdo->query('SHOW TABLES')->fetchAll(PDO::FETCH_COLUMN);
    $counts = [];
    foreach ($tables as $table) {
        $safeTable = str_replace('`', '', (string) $table);
        $counts[$safeTable] = (int) $pdo->query("SELECT COUNT(*) FROM `{$safeTable}`")->fetchColumn();
    }

    return [
        'schema_statements' => $schemaStatements,
        'seed_executed' => $seeded,
        'seed_statements' => $seedStatements,
        'tables' => $tables,
        'row_counts' => $counts,
    ];
}
