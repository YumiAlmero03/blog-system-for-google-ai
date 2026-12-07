<?php
declare(strict_types=1);

require_once __DIR__ . '/../../../includes/database.php';

/** Exact country tokens, including the API's existing PHILIPPINES alias. */
function games_ph_allowed_sql(string $column = 'restrictions', ?PDO $pdo = null): string
{
    if ($pdo ? app_db_is_mysql($pdo) : app_database_driver() === 'mysql') {
        return "NOT EXISTS (
            SELECT 1
            FROM JSON_TABLE(CASE WHEN COALESCE(JSON_VALID($column), 0) = 0 THEN JSON_ARRAY(COALESCE($column, ''))
                                 WHEN JSON_TYPE($column) = 'STRING' THEN JSON_ARRAY(JSON_EXTRACT($column, '$'))
                                 ELSE JSON_EXTRACT($column, '$') END, '$' COLUMNS (
                NESTED PATH '$[*]' COLUMNS (array_value JSON PATH '$'),
                NESTED PATH '$.*' COLUMNS (object_value JSON PATH '$')
            )) AS countries
            WHERE FIND_IN_SET('PH', REPLACE(UPPER(JSON_UNQUOTE(COALESCE(array_value, object_value))), ' ', '') COLLATE utf8mb4_0900_bin) > 0
               OR FIND_IN_SET('PHILIPPINES', REPLACE(UPPER(JSON_UNQUOTE(COALESCE(array_value, object_value))), ' ', '') COLLATE utf8mb4_0900_bin) > 0
        )";
    }
    return "NOT EXISTS (
        SELECT 1
        FROM json_each(CASE WHEN json_valid($column) THEN $column
                            ELSE json_array(COALESCE($column, '')) END)
        WHERE instr(',' || replace(upper(value), ' ', '') || ',', ',PH,') > 0
           OR instr(',' || replace(upper(value), ' ', '') || ',', ',PHILIPPINES,') > 0
    )";
}
