<?php
final class Database
{
    public function pdo(): PDO
    {
        $c = require __DIR__ . '/../config/db.php';
        if (!preg_match('/^[A-Za-z0-9_]+$/', $c['dbname'])) {
            throw new RuntimeException('Nome database non valido');
        }

        // Crea il DB se manca
        if (!empty($c['auto_create_db'])) {
            $dsnNoDb = "mysql:host={$c['host']};port={$c['port']};charset={$c['charset']}";
            $pdoAdmin = new PDO($dsnNoDb, $c['user'], $c['pass'], [
                PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            ]);
            $charset = $c['charset'] ?? 'utf8mb4';
            $collate = $c['collation'] ?? 'utf8mb4_0900_ai_ci';
            $db = $c['dbname'];

            // CREATE DATABASE IF NOT EXISTS ... CHARACTER SET ... COLLATE ...
            $pdoAdmin->exec("CREATE DATABASE IF NOT EXISTS `$db` CHARACTER SET $charset COLLATE $collate"); // MySQL 8 ok
        }

        // Connessione al DB target (con charset nel DSN)
        $dsn = "mysql:host={$c['host']};port={$c['port']};dbname={$c['dbname']};charset={$c['charset']}";
        return new PDO($dsn, $c['user'], $c['pass'], [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        ]);
    }
}
