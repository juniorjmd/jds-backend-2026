-- Comprobación DBA de solo lectura. Ejecutar antes del primer DDL y como postflight.
-- Vincular los cuatro valores de identidad como literales SQL y limitar las cuentas a un host.
DELIMITER //
BEGIN NOT ATOMIC
    DECLARE v_general VARCHAR(128) DEFAULT {{USUARIO_RUNTIME_GENERAL}};
    DECLARE v_general_host VARCHAR(255) DEFAULT {{HOST_RUNTIME_GENERAL}};
    DECLARE v_compra VARCHAR(128) DEFAULT {{USUARIO_RUNTIME_COMPRA}};
    DECLARE v_compra_host VARCHAR(255) DEFAULT {{HOST_RUNTIME_COMPRA}};
    DECLARE v_anterior VARCHAR(128) DEFAULT {{USUARIO_RUNTIME_ANTERIOR}};
    DECLARE v_anterior_host VARCHAR(255) DEFAULT {{HOST_RUNTIME_ANTERIOR}};
    DECLARE v_general_grantee VARCHAR(400);
    DECLARE v_compra_grantee VARCHAR(400);

    IF NOT (DATABASE() <=> {{ESQUEMA}}) OR @@hostname <> {{SERVIDOR}} OR @@port <> {{PUERTO}}
       OR v_general IS NULL OR v_compra IS NULL OR v_general = v_compra
       OR v_general NOT REGEXP '^[a-zA-Z0-9_]+$' OR v_compra NOT REGEXP '^[a-zA-Z0-9_]+$'
       OR v_general_host IS NULL OR v_compra_host IS NULL
       OR v_general_host REGEXP '[%_]' OR v_compra_host REGEXP '[%_]'
       OR v_anterior IS NULL OR v_anterior IN (v_general, v_compra)
       OR v_anterior NOT REGEXP '^[a-zA-Z0-9_]+$'
       OR (SELECT COUNT(*) FROM mysql.user WHERE User IN (v_general, v_compra)) <> 2
       OR NOT EXISTS (SELECT 1 FROM mysql.user WHERE User = v_general AND Host = v_general_host AND is_role = 'N')
       OR NOT EXISTS (SELECT 1 FROM mysql.user WHERE User = v_compra AND Host = v_compra_host AND is_role = 'N') THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Destino o identidades runtime ambiguos';
    END IF;
    SET v_general_grantee = CONCAT(QUOTE(v_general), '@', QUOTE(v_general_host));
    SET v_compra_grantee = CONCAT(QUOTE(v_compra), '@', QUOTE(v_compra_host));

    IF (SELECT COUNT(*) FROM mysql.global_priv WHERE User = v_anterior) <> 1
       OR NOT EXISTS (
           SELECT 1 FROM mysql.global_priv WHERE User = v_anterior AND Host = v_anterior_host
             AND JSON_UNQUOTE(JSON_EXTRACT(Priv, '$.account_locked')) IN ('true', '1')
       ) OR EXISTS (SELECT 1 FROM information_schema.PROCESSLIST WHERE USER = v_anterior) THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'La cuenta anterior no está bloqueada o conserva sesiones';
    END IF;
    IF @@log_bin = 1 AND @@binlog_format NOT IN ('ROW', 'MIXED') THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'READ COMMITTED requiere binlog ROW o MIXED';
    END IF;

    IF EXISTS (SELECT 1 FROM mysql.roles_mapping WHERE User IN (v_general, v_compra, 'PUBLIC'))
       OR EXISTS (SELECT 1 FROM mysql.proxies_priv WHERE User IN (v_general, v_compra)
                    OR Proxied_user IN (v_general, v_compra))
       OR EXISTS (SELECT 1 FROM information_schema.USER_PRIVILEGES
                  WHERE (GRANTEE IN (v_general_grantee, v_compra_grantee) OR GRANTEE LIKE '''PUBLIC''@%')
                    AND (PRIVILEGE_TYPE <> 'USAGE' OR IS_GRANTABLE = 'YES'))
       OR EXISTS (SELECT 1 FROM information_schema.SCHEMA_PRIVILEGES
                  WHERE GRANTEE IN (v_general_grantee, v_compra_grantee) OR GRANTEE LIKE '''PUBLIC''@%')
       OR EXISTS (SELECT 1 FROM mysql.db WHERE User IN (v_general, v_compra, 'PUBLIC')) THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Runtime con concesiones globales, de esquema, rol o proxy';
    END IF;

    IF EXISTS (
        SELECT 1 FROM mysql.procs_priv
        WHERE User IN (v_general, v_compra, 'PUBLIC')
          AND (Db <> DATABASE() OR CAST(Proc_priv AS CHAR) <> 'Execute' OR User = 'PUBLIC'
               OR Routine_name IN ('sp_registrar_compra_bloqueada', 'sp_aplicar_compra_idempotente',
                                   'sp_generar_movimientos_cuenta_inventario_compra'))
    ) OR EXISTS (
        SELECT 1 FROM information_schema.TABLE_PRIVILEGES
        WHERE (GRANTEE IN (v_general_grantee, v_compra_grantee) OR GRANTEE LIKE '''PUBLIC''@%')
          AND (TABLE_SCHEMA <> DATABASE() OR IS_GRANTABLE = 'YES' OR GRANTEE LIKE '''PUBLIC''@%'
               OR PRIVILEGE_TYPE NOT IN ('SELECT', 'INSERT', 'UPDATE', 'DELETE')
               OR (TABLE_NAME = 'documentos_compra_aplicaciones' AND PRIVILEGE_TYPE <> 'SELECT')
               OR (TABLE_NAME = 'documentos_compra_ediciones'
                   AND (GRANTEE <> v_compra_grantee OR PRIVILEGE_TYPE <> 'SELECT'))
               OR TABLE_NAME = 'session'
               OR (TABLE_NAME = 'vw_session' AND (GRANTEE <> v_general_grantee OR PRIVILEGE_TYPE <> 'SELECT')))
    ) OR EXISTS (
        SELECT 1 FROM information_schema.COLUMN_PRIVILEGES
        WHERE (GRANTEE IN (v_general_grantee, v_compra_grantee) OR GRANTEE LIKE '''PUBLIC''@%')
          AND (TABLE_SCHEMA <> DATABASE() OR IS_GRANTABLE = 'YES' OR GRANTEE LIKE '''PUBLIC''@%'
               OR (TABLE_NAME = 'documentos_compra_aplicaciones' AND PRIVILEGE_TYPE <> 'SELECT')
               OR (TABLE_NAME = 'documentos_compra_ediciones' AND (GRANTEE <> v_compra_grantee
                   OR NOT (PRIVILEGE_TYPE = 'SELECT'
                       OR (PRIVILEGE_TYPE = 'INSERT' AND COLUMN_NAME IN ('request_key', 'fingerprint', 'receipt_for', 'response_json')))))
               OR (TABLE_NAME = 'session' AND (GRANTEE <> v_general_grantee OR NOT (
                   (PRIVILEGE_TYPE = 'SELECT' AND COLUMN_NAME = 'key')
                   OR (PRIVILEGE_TYPE = 'UPDATE' AND COLUMN_NAME = 'estado'))))
               OR (TABLE_NAME = 'vw_session' AND (GRANTEE <> v_general_grantee OR PRIVILEGE_TYPE <> 'SELECT')))
    ) THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Concesión de objeto incompatible con compras o journal';
    END IF;
END//
DELIMITER ;
