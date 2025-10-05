<?php
final class CSVService
{
    public static function sanitizeIdentifier(string $id): string
    {
        $id = preg_replace('/\W+/', '_', strtolower($id));
        return preg_replace('/^(\d)/', '_$1', $id);
    }

    private static function stripBom(string $s): string
    {
        return preg_replace('/^\xEF\xBB\xBF/', '', $s);
    }

    public static function detectType(string $value): string
    {
        if ($value === '' || $value === null)
            return 'VARCHAR(255)';
        if (ctype_digit((string) $value))
            return 'BIGINT';
        if (is_numeric($value))
            return 'DECIMAL(20,6)';
        if (preg_match('/^\d{4}-\d{2}-\d{2}/', (string) $value))
            return 'DATETIME';
        return 'VARCHAR(255)';
    }

    private static function detectDelimiter(string $path, array $candidates = [',', ';', "\t", '|']): string
    {
        $h = fopen($path, 'rb');
        if (!$h)
            throw new RuntimeException('Impossibile aprire il CSV');
        $lines = [];
        while (count($lines) < 10 && ($line = fgets($h)) !== false) {
            if ($line === "")
                continue;
            if (empty($lines)) {
                $line = preg_replace('/^\xEF\xBB\xBF/', '', $line);
            }
            $lines[] = $line;
        }
        fclose($h);

        $best = ['d' => ',', 'score' => -1, 'cols' => 0];
        foreach ($candidates as $d) {
            $counts = [];
            foreach ($lines as $ln) {
                $counts[] = count(str_getcsv($ln, $d));
            }
            $freq = array_count_values($counts);
            arsort($freq);
            $modeCols = (int) array_key_first($freq);
            $score = $freq[$modeCols] ?? 0;
            if ($modeCols > 1 && ($score > $best['score'] || ($score === $best['score'] && $modeCols > $best['cols']))) {
                $best = ['d' => $d, 'score' => $score, 'cols' => $modeCols];
            }
        }
        return $best['d'];
    }

    private static function readSampleRows(string $path, string $delim, int $n): array
    {
        $f = new SplFileObject($path, 'r');
        $f->setFlags(SplFileObject::READ_CSV | SplFileObject::READ_AHEAD | SplFileObject::SKIP_EMPTY | SplFileObject::DROP_NEW_LINE);
        $f->setCsvControl($delim);
        $f->fgetcsv(); // salta header
        $rows = [];
        for ($i = 0; $i < $n && !$f->eof(); $i++) {
            $r = $f->fgetcsv();
            if ($r === false || $r === [null])
                continue;
            $rows[] = $r;
        }
        return $rows;
    }

    private static function createTable(PDO $pdo, string $table, array $cols, array $types): void
    {
        $defs = [];
        foreach ($cols as $i => $c) {
            $defs[] = "`$c` {$types[$i]} NULL";
        }
        $sql = "CREATE TABLE `$table` (id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT, "
            . implode(',', $defs) . ", PRIMARY KEY(id)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4";
        $pdo->exec($sql);
    }

    private static function uniqueTableName(PDO $pdo, string $base): string
    {
        $candidate = $base . '_' . date('Ymd_His');
        while ($pdo->query("SHOW TABLES LIKE " . $pdo->quote($candidate))->fetchColumn()) {
            usleep(100000);
            $candidate = $base . '_' . date('Ymd_His');
        }
        return $candidate;
    }

    private static function ensureTable(PDO $pdo, string $requested, array $cols, array $types, string $mode): array
    {
        $table = self::sanitizeIdentifier($requested) ?: ('import_' . date('Ymd_His'));
        $exists = $pdo->query("SHOW TABLES LIKE " . $pdo->quote($table))->fetchColumn();

        if ($exists) {
            $existingCols = $pdo->query("SHOW COLUMNS FROM `$table`")->fetchAll(PDO::FETCH_COLUMN, 0);
            $existingNoId = array_values(array_filter($existingCols, fn($c) => $c !== 'id'));
            if ($existingNoId !== $cols) {
                if ($mode === 'replace') {
                    $pdo->exec("DROP TABLE `$table`");
                    self::createTable($pdo, $table, $cols, $types);
                    return [$table, true];
                } elseif ($mode === 'append') {
                    throw new RuntimeException("La tabella `$table` esiste ma lo schema non coincide con l'header del CSV.");
                } else { // autoname (default)
                    $table = self::uniqueTableName($pdo, $table);
                    self::createTable($pdo, $table, $cols, $types);
                    return [$table, true];
                }
            }
            return [$table, false]; // stessa struttura → append
        }

        self::createTable($pdo, $table, $cols, $types);
        return [$table, true];
    }

    /**
     * Import principale
     * @return array{0:bool(created),1:int(rows),2:string(table),3:string(delimiter)}
     */
    public static function importCsvToMySQL(PDO $pdo, string $path, string $requestedTable, ?string $sep = null, string $mode = 'autoname'): array
    {
        $delim = $sep ?? self::detectDelimiter($path);

        // 1) Header
        $f = new SplFileObject($path, 'r');
        $f->setFlags(SplFileObject::READ_CSV | SplFileObject::READ_AHEAD | SplFileObject::SKIP_EMPTY | SplFileObject::DROP_NEW_LINE);
        $f->setCsvControl($delim);
        $header = $f->fgetcsv();
        if (!$header || count($header) < 1)
            throw new RuntimeException('Header CSV non valido');
        if (isset($header[0]) && is_string($header[0]))
            $header[0] = self::stripBom($header[0]);
        $cols = array_map(fn($h) => self::sanitizeIdentifier($h ?: 'col'), $header);

        // 2) Tipi
        $samples = self::readSampleRows($path, $delim, 100);
        $types = [];
        foreach ($cols as $i => $col) {
            $firstNonEmpty = '';
            foreach ($samples as $r) {
                $v = $r[$i] ?? '';
                if ($v !== '' && $v !== null) {
                    $firstNonEmpty = (string) $v;
                    break;
                }
            }
            $types[$i] = self::detectType($firstNonEmpty);
        }

        // 3) Tabella
        [$table, $created] = self::ensureTable($pdo, $requestedTable, $cols, $types, $mode);

        // 4) INSERT
        $ph = '(' . implode(',', array_fill(0, count($cols), '?')) . ')';
        $sql = "INSERT INTO `$table` (`" . implode('`,`', $cols) . "`) VALUES $ph";
        $stmt = $pdo->prepare($sql);

        $fin = new SplFileObject($path, 'r');
        $fin->setFlags(SplFileObject::READ_CSV | SplFileObject::READ_AHEAD | SplFileObject::SKIP_EMPTY | SplFileObject::DROP_NEW_LINE);
        $fin->setCsvControl($delim);
        $fin->fgetcsv(); // salta header

        $pdo->beginTransaction();
        $count = 0;
        while (!$fin->eof()) {
            $row = $fin->fgetcsv();
            if ($row === false || $row === [null])
                continue;
            $row = array_map(function ($v) {
                if ($v === '' || $v === null)
                    return null;
                return is_string($v) ? trim($v) : $v;
            }, $row);
            $row = array_pad(array_slice($row, 0, count($cols)), count($cols), null);
            $stmt->execute($row);
            $count++;
        }
        $pdo->commit();

        return [$created, $count, $table, $delim];
    }
}
