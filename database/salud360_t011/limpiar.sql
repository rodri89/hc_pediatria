-- Borra los datos de prueba de las specs 011 y 012 (rango de ids 900000 a 900999) de la base descartable
-- `hc_pediatrica_t011`. En el orden de las claves foráneas: primero lo que cuelga.
-- Uso:  mysql --defaults-extra-file=<cnf> hc_pediatrica_t011 < database/salud360_t011/limpiar.sql

USE hc_pediatrica_t011;
SET NAMES utf8mb4;

START TRANSACTION;
-- Lo de `cargar_http.sql`: sesión de prueba, cartera y médicos sintéticos.
DELETE FROM salud360_token_cache    WHERE user_id BETWEEN 900000 AND 900999;
DELETE FROM medico_licencias        WHERE id BETWEEN 900000 AND 900999 OR medico_user_id BETWEEN 900000 AND 900999;
DELETE FROM medico_pacientes        WHERE id BETWEEN 900000 AND 900999 OR medico_user_id BETWEEN 900000 AND 900999;
DELETE FROM users                   WHERE id BETWEEN 900000 AND 900999;
DELETE FROM usuario_tipo            WHERE id = 2 AND tipo = 'Médico (prueba T011)';
DELETE FROM usuario_tipo            WHERE id = 1 AND tipo = 'Administrador (prueba licencias)';
DELETE FROM internaciones           WHERE id BETWEEN 900000 AND 900999 OR paciente_id BETWEEN 900000 AND 900999;
DELETE FROM antecedentes_familiares WHERE id BETWEEN 900000 AND 900999 OR paciente_id BETWEEN 900000 AND 900999;
DELETE FROM antecedentes_personales WHERE id BETWEEN 900000 AND 900999 OR paciente_id BETWEEN 900000 AND 900999;
-- Spec 012 (`cargar_t012.sql`): los hitos por paciente, antes que las consultas (clave foránea). Las filas con
-- `consulta_id = 0` o de una consulta que no existe se borran por el paciente. El catálogo no se toca.
DELETE FROM desarrollo_madurativo_pacientes WHERE id BETWEEN 900000 AND 900999 OR paciente_id BETWEEN 900000 AND 900999
                                              OR consulta_id BETWEEN 900000 AND 900999;
DELETE FROM consultas               WHERE id BETWEEN 900000 AND 900999 OR paciente_id BETWEEN 900000 AND 900999;
DELETE FROM pacientes               WHERE id BETWEEN 900000 AND 900999;
COMMIT;
