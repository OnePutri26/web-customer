<?php
/*
|--------------------------------------------------------------------------
| YESNET - Struktur tabel Laporan Gangguan
|--------------------------------------------------------------------------
| File: inc/complaint_schema.php
|
| Membuat tabel complaint, complaint_histories, dan complaint_attachments
| jika belum ada, serta menambahkan kolom yang kurang. Data lama TIDAK
| diubah atau dihapus. Dipanggil otomatis oleh halaman complaint*.php.
|
| Jika user database tidak punya izin CREATE/ALTER, jalankan
| database/migrasi_complaint.sql lewat phpMyAdmin.
*/

if (!function_exists('yesnetComplaintEnsureSchema')) {

    function yesnetComplaintSchemaTableExists(mysqli $conn, string $table): bool
    {
        $table = $conn->real_escape_string($table);
        $result = $conn->query("SHOW TABLES LIKE '{$table}'");
        return $result && $result->num_rows > 0;
    }

    function yesnetComplaintSchemaColumns(mysqli $conn, string $table): array
    {
        $columns = [];
        $result = $conn->query("SHOW COLUMNS FROM `{$table}`");
        while ($result && ($row = $result->fetch_assoc())) {
            $columns[strtolower((string) $row['Field'])] = true;
        }
        return $columns;
    }

    /**
     * Pastikan tabel laporan gangguan siap dipakai.
     * Mengembalikan true jika ketiga tabel beserta kolom wajibnya tersedia.
     */
    function yesnetComplaintEnsureSchema(mysqli $conn): bool
    {
        static $ready = null;
        if ($ready !== null) {
            return $ready;
        }

        $tables = [
            'complaint' => [
                'create' => "
                    CREATE TABLE IF NOT EXISTS complaint (
                        id               INT UNSIGNED NOT NULL AUTO_INCREMENT,
                        id_customer      INT NOT NULL,
                        complaint_code   VARCHAR(40) NOT NULL,
                        category         VARCHAR(50) NOT NULL DEFAULT 'other',
                        subject          VARCHAR(150) NOT NULL,
                        description      TEXT NOT NULL,
                        priority         VARCHAR(20) NOT NULL DEFAULT 'medium',
                        status           VARCHAR(30) NOT NULL DEFAULT 'pending',
                        assigned_user_id INT NULL DEFAULT NULL,
                        created_at       DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                        updated_at       DATETIME NULL DEFAULT NULL ON UPDATE CURRENT_TIMESTAMP,
                        PRIMARY KEY (id),
                        UNIQUE KEY uq_complaint_code (complaint_code),
                        KEY idx_complaint_customer (id_customer, created_at)
                    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
                ",
                'columns' => [
                    'id_customer'      => 'INT NOT NULL DEFAULT 0',
                    'complaint_code'   => 'VARCHAR(40) NULL DEFAULT NULL',
                    'category'         => "VARCHAR(50) NOT NULL DEFAULT 'other'",
                    'subject'          => "VARCHAR(150) NOT NULL DEFAULT ''",
                    'description'      => 'TEXT NULL',
                    'priority'         => "VARCHAR(20) NOT NULL DEFAULT 'medium'",
                    'status'           => "VARCHAR(30) NOT NULL DEFAULT 'pending'",
                    'assigned_user_id' => 'INT NULL DEFAULT NULL',
                    'created_at'       => 'DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP',
                ],
            ],
            'complaint_histories' => [
                'create' => "
                    CREATE TABLE IF NOT EXISTS complaint_histories (
                        id            INT UNSIGNED NOT NULL AUTO_INCREMENT,
                        complaint_id  INT UNSIGNED NOT NULL,
                        actor_user_id INT NULL DEFAULT NULL,
                        actor_name    VARCHAR(120) NOT NULL DEFAULT '',
                        event_type    VARCHAR(40) NOT NULL DEFAULT 'note',
                        description   TEXT NOT NULL,
                        old_status    VARCHAR(30) NULL DEFAULT NULL,
                        new_status    VARCHAR(30) NULL DEFAULT NULL,
                        created_at    DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                        PRIMARY KEY (id),
                        KEY idx_history_complaint (complaint_id, created_at)
                    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
                ",
                'columns' => [
                    'complaint_id'  => 'INT UNSIGNED NOT NULL DEFAULT 0',
                    'actor_user_id' => 'INT NULL DEFAULT NULL',
                    'actor_name'    => "VARCHAR(120) NOT NULL DEFAULT ''",
                    'event_type'    => "VARCHAR(40) NOT NULL DEFAULT 'note'",
                    'description'   => 'TEXT NULL',
                    'old_status'    => 'VARCHAR(30) NULL DEFAULT NULL',
                    'new_status'    => 'VARCHAR(30) NULL DEFAULT NULL',
                    'created_at'    => 'DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP',
                ],
            ],
            'complaint_attachments' => [
                'create' => "
                    CREATE TABLE IF NOT EXISTS complaint_attachments (
                        id           INT UNSIGNED NOT NULL AUTO_INCREMENT,
                        complaint_id INT UNSIGNED NOT NULL,
                        mime_type    VARCHAR(50) NOT NULL,
                        contents     MEDIUMBLOB NOT NULL,
                        created_at   DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                        PRIMARY KEY (id),
                        KEY idx_attachment_complaint (complaint_id)
                    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
                ",
                'columns' => [
                    'complaint_id' => 'INT UNSIGNED NOT NULL DEFAULT 0',
                    'mime_type'    => "VARCHAR(50) NOT NULL DEFAULT ''",
                    'contents'     => 'MEDIUMBLOB NULL',
                ],
            ],
        ];

        $ready = true;

        foreach ($tables as $table => $def) {
            try {
                if (!yesnetComplaintSchemaTableExists($conn, $table)) {
                    $conn->query($def['create']);
                    continue;
                }

                $existing = yesnetComplaintSchemaColumns($conn, $table);
                foreach ($def['columns'] as $column => $type) {
                    if (!isset($existing[$column])) {
                        $conn->query("ALTER TABLE `{$table}` ADD COLUMN `{$column}` {$type}");
                    }
                }
            } catch (Throwable $e) {
                $ready = false;
                error_log('[COMPLAINT] Tabel ' . $table . ' belum siap: ' . $e->getMessage()
                    . ' -> jalankan database/migrasi_complaint.sql lewat phpMyAdmin.');
            }
        }

        return $ready;
    }
}