-- Lo que necesitan las pruebas por HTTP de la spec 011 sobre `hc_pediatrica_t011`, encima de `cargar.sql`: dos
-- médicos sintéticos, su cartera y una sesión de prueba en `salud360_token_cache`, así el middleware acepta el token
-- sin preguntarle a turnosonlinebb. El token NO está en este archivo: lo genera quien corre las pruebas y lo pasa en
-- la variable @token. Solo se guarda su hash, como hace la API. `limpiar.sql` borra todo esto.
-- Uso:  mysql --defaults-extra-file=<cnf> -e "SET @token='<token de prueba>'; SOURCE database/salud360_t011/cargar_http.sql;"

USE hc_pediatrica_t011;
SET NAMES utf8mb4;

START TRANSACTION;

-- `users.usuario_tipo` tiene clave foránea al catálogo `usuario_tipo`, que en la base descartable nace vacío.
INSERT INTO usuario_tipo (id, tipo, activo, created_at, updated_at) VALUES (2, 'Médico (prueba T011)', 1, NOW(), NOW());

INSERT INTO users (id, name, email, email_verified_at, password, usuario_tipo, perfil, foto, medico_id_tobb, activo, remember_token, created_at, updated_at) VALUES
  (900900, 'Médico T011 Prueba', 'medico.t011@ejemplo.invalid', NULL, '', 2, 0, '', 900900, 1, NULL, NOW(), NOW()),
  (900901, 'Otro Médico T011 Prueba', 'otro.medico.t011@ejemplo.invalid', NULL, '', 2, 0, '', 900901, 1, NULL, NOW(), NOW());

INSERT INTO medico_pacientes (id, medico_user_id, paciente_id, activo, created_at, updated_at) VALUES
  (900701, 900900, 900001, 1, NOW(), NOW()),
  (900702, 900900, 900002, 1, NOW(), NOW()),
  (900703, 900900, 900003, 1, NOW(), NOW()),
  (900704, 900901, 900001, 1, NOW(), NOW());

-- Desde la spec 008 de Salud 360 la API exige la licencia vigente (sin fila no entra): una por médico, a un año.
INSERT INTO medico_licencias (id, medico_user_id, fecha_aviso_expiracion, fecha_expiracion_licencia, importe, activo, created_at, updated_at) VALUES
  (900901, 900900, CURDATE() + INTERVAL 335 DAY, CURDATE() + INTERVAL 365 DAY, '0', 1, NOW(), NOW()),
  (900902, 900901, CURDATE() + INTERVAL 335 DAY, CURDATE() + INTERVAL 365 DAY, '0', 1, NOW(), NOW());

INSERT INTO salud360_token_cache (token_hash, user_id, medico_id_tobb, perfil_json, expira_en, ultimo_uso_en, created_at, updated_at)
  VALUES (SHA2(@token, 256), 900900, 900900, '{"rol":"medico","medico":{"id":900900}}', NOW() + INTERVAL 2 HOUR, NOW(), NOW(), NOW());

COMMIT;
