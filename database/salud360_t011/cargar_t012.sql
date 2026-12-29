-- Spec 012 de Salud 360 (desarrollo madurativo como en la web), T1: casos del bloque `desarrollo_paciente`. TODO
-- INVENTADO: nombres, documentos, fechas y textos no son de ninguna persona. Solo para la base descartable
-- `hc_pediatrica_t011`, en el rango de ids 900000–900999 (`limpiar.sh` / `limpiar.sql` lo borran).
--
-- Requisitos, en este orden: `armar.sh`, `catalogo_t012.sh` (el catálogo de hitos), `cargar.sql` y `cargar_http.sql`
-- (médicos sintéticos 900900 y 900901, que usa la cartera de acá).
-- Uso:  mysql --defaults-extra-file=<cnf> < database/salud360_t011/cargar_t012.sql
--
-- Paciente 900020 (consultas del médico 900900 salvo la abierta de otro médico). La fecha clínica es `created_at`.
--   900801  2025-12-20  cerrada                 hitos del tramo 6 y la observación
--   900802  2026-03-20  cerrada                 tramo 9; «no logrado» que tapa un logrado anterior; una fila checked = 2
--   900803  2026-06-20 18:00  cerrada  ┐ mismo día: gana la de id mayor (900804), aunque se creó más temprano
--   900804  2026-06-20 09:00  cerrada  ┘ y aunque su fila tenga un id menor
--   900805  2026-09-20  ABIERTA de otro médico (900901): cuenta
--   900806  2026-10-20  dada de baja (activo 0): no cuenta
--   900807  2026-12-28  abierta propia, sin hitos (edad guardada 18)
-- Filas que no cuentan: la observación (hito 31), `checked = 2` fuera de la observación, una fila dada de baja
-- (activo 0), las de la consulta dada de baja, una con `consulta_id = 0` y una de una consulta que no existe.
--
-- Resultado esperado del bloque (T3), con el catálogo de la web:
--   valores: dm_70 = 0 (900801, 2025-12-20)   dm_71 = 1 (900801)   dm_75 = 0 (900802, 2026-03-20)
--            dm_93 = 1 (900802)               dm_105 = 0 (900804, 2026-06-20)   dm_107 = 1 (900805, 2026-09-20)
--            y nada de los hitos 31, 76, 94, 108, 109 ni 110.
--   tramos:  900801 → 6 (su primera fila es la observación y no cuenta; la siguiente es un «no logrado» del tramo 6)
--            900802 → 9 (su primera fila es checked = 2 del tramo 6 y no cuenta)
--            900803 → 12 (su primera fila está dada de baja, del tramo 9, y no cuenta)
--            900804 → 12, 900805 → 12; sin 900806 (dada de baja) ni 900807 (sin hitos).
--
-- Paciente 900021, sin ningún hito: tres consultas cerradas con edad guardada -2, 0 y 30 (tramo por la fecha de
-- nacimiento en las dos primeras y de 24 meses en la última, RF-12).

USE hc_pediatrica_t011;
SET NAMES utf8mb4;
SET SESSION sql_mode = 'ONLY_FULL_GROUP_BY,STRICT_TRANS_TABLES,NO_ZERO_IN_DATE,NO_ZERO_DATE,ERROR_FOR_DIVISION_BY_ZERO,NO_AUTO_CREATE_USER,NO_ENGINE_SUBSTITUTION';

START TRANSACTION;

INSERT INTO pacientes (id, paciente_id_tobb, nombre, apellido, dni, telefono, domicilio, mail, fecha_nacimiento, obra_social,
    numero_afiliado, obra_social_plan, obra_social_foto, sexo, nombre_padre, nombre_madre, cantidad_hermanos, localidad, activo,
    created_at, updated_at) VALUES
  (900020, 0, 'Prueba', 'T012 Desarrollo', 99012020, '', '', '', '2025-06-15', '', '', '', '', 'F', '', '', 0, '', 1, '2025-06-20 10:00:00', '2025-06-20 10:00:00'),
  (900021, 0, 'Prueba', 'T012 Sin Hitos', 99012021, '', '', '', '2024-01-10', '', '', '', '', 'M', '', '', 0, '', 1, '2024-01-15 10:00:00', '2024-01-15 10:00:00');

INSERT INTO medico_pacientes (id, medico_user_id, paciente_id, activo, created_at, updated_at) VALUES
  (900720, 900900, 900020, 1, NOW(), NOW()),
  (900721, 900900, 900021, 1, NOW(), NOW()),
  (900722, 900901, 900020, 1, NOW(), NOW());

INSERT INTO consultas (id, paciente_id, medico_id, tipo_consulta, es_foto, edad_paciente, edad_mostrar, activo, created_at, updated_at) VALUES
  (900801, 900020, 900900, 1, 0, 6, '', 1, '2025-12-20 10:00:00', '2025-12-20 10:00:00'),
  (900802, 900020, 900900, 1, 0, 9, '', 1, '2026-03-20 10:00:00', '2026-03-20 10:00:00'),
  (900803, 900020, 900900, 1, 0, 12, '', 1, '2026-06-20 18:00:00', '2026-06-20 18:00:00'),
  (900804, 900020, 900900, 1, 0, 12, '', 1, '2026-06-20 09:00:00', '2026-06-20 09:00:00'),
  (900805, 900020, 900901, 1, 0, 15, '', 2, '2026-09-20 10:00:00', '2026-09-20 10:00:00'),
  (900806, 900020, 900900, 1, 0, 16, '', 0, '2026-10-20 10:00:00', '2026-10-20 10:00:00'),
  (900807, 900020, 900900, 1, 0, 18, '', 2, '2026-12-28 10:00:00', '2026-12-28 10:00:00'),
  (900810, 900021, 900900, 1, 0, -2, '', 1, '2025-03-10 10:00:00', '2025-03-10 10:00:00'),
  (900811, 900021, 900900, 1, 0, 0, '', 1, '2025-09-10 10:00:00', '2025-09-10 10:00:00'),
  (900812, 900021, 900900, 1, 0, 30, '', 1, '2026-07-10 10:00:00', '2026-07-10 10:00:00');

-- Hitos: 31 Observacion; 70, 71, 75, 76 tramo 6; 93, 94 tramo 9; 105, 107, 108, 109, 110 tramo 12. `checked`: 1 logrado,
-- 0 no logrado, 2 observación (o una fila rara que no cuenta).
INSERT INTO desarrollo_madurativo_pacientes (id, consulta_id, paciente_id, desarrollo_madurativo_id, checked, observacion, activo, created_at, updated_at) VALUES
  (900830, 900801, 900020, 31, 2, 'Observación inventada de la consulta (T012)', 1, '2025-12-20 10:05:00', '2025-12-20 10:05:00'),
  (900831, 900801, 900020, 70, 0, '', 1, '2025-12-20 10:05:00', '2025-12-20 10:05:00'),
  (900832, 900801, 900020, 71, 1, '', 1, '2025-12-20 10:05:00', '2025-12-20 10:05:00'),
  (900833, 900801, 900020, 75, 1, '', 1, '2025-12-20 10:05:00', '2025-12-20 10:05:00'),
  (900834, 900802, 900020, 76, 2, '', 1, '2026-03-20 10:05:00', '2026-03-20 10:05:00'),
  (900835, 900802, 900020, 93, 1, '', 1, '2026-03-20 10:05:00', '2026-03-20 10:05:00'),
  (900836, 900802, 900020, 75, 0, '', 1, '2026-03-20 10:05:00', '2026-03-20 10:05:00'),
  (900837, 900803, 900020, 94, 1, '', 0, '2026-06-20 18:05:00', '2026-06-20 18:05:00'),
  (900838, 900804, 900020, 105, 0, '', 1, '2026-06-20 09:05:00', '2026-06-20 09:05:00'),
  (900839, 900803, 900020, 105, 1, '', 1, '2026-06-20 18:05:00', '2026-06-20 18:05:00'),
  (900840, 900805, 900020, 107, 1, '', 1, '2026-09-20 10:05:00', '2026-09-20 10:05:00'),
  (900841, 900806, 900020, 108, 1, '', 1, '2026-10-20 10:05:00', '2026-10-20 10:05:00'),
  (900842, 900806, 900020, 93, 0, '', 1, '2026-10-20 10:05:00', '2026-10-20 10:05:00');

COMMIT;

-- Filas sin consulta válida. En la base local `consulta_id` tiene clave foránea a `consultas`, así que no se pueden
-- insertar con las claves encendidas; la regla de la spec las descarta igual (D11), por eso se cargan con las claves
-- apagadas solo para estas dos filas.
SET FOREIGN_KEY_CHECKS = 0;
INSERT INTO desarrollo_madurativo_pacientes (id, consulta_id, paciente_id, desarrollo_madurativo_id, checked, observacion, activo, created_at, updated_at) VALUES
  (900843, 0, 900020, 109, 1, '', 1, '2026-11-01 10:05:00', '2026-11-01 10:05:00'),
  (900844, 900899, 900020, 110, 1, '', 1, '2026-11-02 10:05:00', '2026-11-02 10:05:00');
SET FOREIGN_KEY_CHECKS = 1;
