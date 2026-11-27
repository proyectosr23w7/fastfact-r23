-- Seleccionar primero la base de datos de la instalacion y realizar un respaldo.
-- Alternativa a artisan migrate para esta unica migracion. No modifica codigos,
-- autorizaciones fiscales ni municipios ya configurados.
SET @add_departamento = IF(
    EXISTS (
        SELECT 1 FROM information_schema.COLUMNS
        WHERE TABLE_SCHEMA = DATABASE()
          AND TABLE_NAME = 'sucursales' AND COLUMN_NAME = 'departamento'
    ),
    'SELECT 1',
    'ALTER TABLE `sucursales` ADD COLUMN `departamento` VARCHAR(30) NOT NULL DEFAULT ''LA PAZ'' AFTER `municipio`'
);
PREPARE stmt FROM @add_departamento;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;

UPDATE `sucursales` SET `departamento` = 'LA PAZ'
WHERE `departamento` IS NULL OR TRIM(`departamento`) = '';
UPDATE `sucursales` SET `municipio` = 'LA PAZ'
WHERE `municipio` IS NULL OR TRIM(`municipio`) = '';

SET @next_batch = (SELECT COALESCE(MAX(`batch`), 0) + 1 FROM `migrations`);
INSERT INTO `migrations` (`migration`, `batch`)
SELECT '2026_11_27_000001_add_departamento_to_sucursales_table', @next_batch
WHERE NOT EXISTS (
    SELECT 1 FROM `migrations`
    WHERE `migration` = '2026_11_27_000001_add_departamento_to_sucursales_table'
);
