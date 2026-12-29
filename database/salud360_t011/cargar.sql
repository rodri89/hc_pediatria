-- Datos de prueba de la spec 011 de Salud 360 (antecedentes de pediatría). TODO INVENTADO: nombres, documentos,
-- fechas y textos no son de ninguna persona. Solo para la base descartable `hc_pediatrica_t011` (ver armar.sh).
--
-- Rango de ids reservado: 900000 a 900999 en todas las tablas. `limpiar.sql` borra exactamente ese rango.
-- Uso:  mysql --defaults-extra-file=<cnf> hc_pediatrica_t011 < database/salud360_t011/cargar.sql
--
-- Casos que cubre (los usan T2 a T8):
--   Paciente 900001: 8 ítems de personales numerados 1..8 en consultas cerradas (como «1/8» en la web), uno sin
--     número (0) en una consulta abierta (alta vieja de la app), y uno en una consulta borrada que no cuenta.
--     Familiares: una ficha vieja, la vigente (mayor id con activo = 1) con nota, y una parcial de la app (casillas
--     en 2, nota vacía) en la consulta abierta. Dos internaciones colgadas del ítem 3.
--   Paciente 900002: numeración rota (1, 2, 2, 5) para el script de reparación; sin familiares.
--   Paciente 900003: sin antecedentes, con una consulta abierta (sin ficha vigente de familiares).
--   Paciente 900004: fuera de la cartera del médico 900900 (403). Consulta 900111: del médico 900901 (403 ajena).
-- Las consultas son del médico sintético 900900 (users.id); los médicos, la cartera y el token de prueba los carga
-- `cargar_http.sql`, solo para las pruebas por HTTP.
-- Estados de consulta: 0 borrada, 1 cerrada, 2 abierta. Opciones: 1 sí, 0 no, 2 sin cargar.

USE hc_pediatrica_t011;
SET NAMES utf8mb4;
SET SESSION sql_mode = 'ONLY_FULL_GROUP_BY,STRICT_TRANS_TABLES,NO_ZERO_IN_DATE,NO_ZERO_DATE,ERROR_FOR_DIVISION_BY_ZERO,NO_AUTO_CREATE_USER,NO_ENGINE_SUBSTITUTION';

START TRANSACTION;

INSERT INTO pacientes (id, paciente_id_tobb, nombre, apellido, dni, telefono, domicilio, mail, fecha_nacimiento, obra_social,
    numero_afiliado, obra_social_plan, obra_social_foto, sexo, nombre_padre, nombre_madre, cantidad_hermanos, localidad, activo,
    created_at, updated_at) VALUES
  (900001, 0, 'Prueba', 'T011 Ocho Ítems', 99011001, '', '', '', '2022-03-10', '', '', '', '', 'F', '', '', 0, '', 1, '2026-01-01 10:00:00', '2026-01-01 10:00:00'),
  (900002, 0, 'Prueba', 'T011 Numeración Rota', 99011002, '', '', '', '2021-07-21', '', '', '', '', 'M', '', '', 0, '', 1, '2026-01-01 10:00:00', '2026-01-01 10:00:00'),
  (900003, 0, 'Prueba', 'T011 Sin Antecedentes', 99011003, '', '', '', '2024-11-02', '', '', '', '', 'F', '', '', 0, '', 1, '2026-01-01 10:00:00', '2026-01-01 10:00:00'),
  (900004, 0, 'Prueba', 'T011 Fuera De Cartera', 99011004, '', '', '', '2023-04-15', '', '', '', '', 'M', '', '', 0, '', 1, '2026-01-01 10:00:00', '2026-01-01 10:00:00');

INSERT INTO consultas (id, paciente_id, medico_id, tipo_consulta, es_foto, edad_paciente, edad_mostrar, activo, created_at, updated_at) VALUES
  (900101, 900001, 900900, 1, 0, 0, '', 1, '2026-01-05 10:00:00', '2026-01-05 10:00:00'),
  (900102, 900001, 900900, 1, 0, 0, '', 1, '2026-02-05 10:00:00', '2026-02-05 10:00:00'),
  (900103, 900001, 900900, 1, 0, 0, '', 1, '2026-03-05 10:00:00', '2026-03-05 10:00:00'),
  (900104, 900001, 900900, 1, 0, 0, '', 1, '2026-04-05 10:00:00', '2026-04-05 10:00:00'),
  (900105, 900001, 900900, 1, 0, 0, '', 1, '2026-05-05 10:00:00', '2026-05-05 10:00:00'),
  (900106, 900001, 900900, 1, 0, 0, '', 1, '2026-06-05 10:00:00', '2026-06-05 10:00:00'),
  (900107, 900001, 900900, 1, 0, 0, '', 1, '2026-07-05 10:00:00', '2026-07-05 10:00:00'),
  (900108, 900001, 900900, 1, 0, 0, '', 1, '2026-08-05 10:00:00', '2026-08-05 10:00:00'),
  (900109, 900001, 900900, 1, 0, 0, '', 2, '2026-09-05 10:00:00', '2026-09-05 10:00:00'),
  (900110, 900001, 900900, 1, 0, 0, '', 0, '2026-09-06 10:00:00', '2026-09-06 10:00:00'),
  (900201, 900002, 900900, 1, 0, 0, '', 1, '2026-01-10 10:00:00', '2026-01-10 10:00:00'),
  (900202, 900002, 900900, 1, 0, 0, '', 1, '2026-02-10 10:00:00', '2026-02-10 10:00:00'),
  (900203, 900002, 900900, 1, 0, 0, '', 1, '2026-03-10 10:00:00', '2026-03-10 10:00:00'),
  (900204, 900002, 900900, 1, 0, 0, '', 1, '2026-04-10 10:00:00', '2026-04-10 10:00:00'),
  (900301, 900003, 900900, 1, 0, 0, '', 2, '2026-09-01 10:00:00', '2026-09-01 10:00:00'),
  -- Consulta abierta de otro médico sintético (900901) del mismo paciente: para `403 consulta_ajena`.
  (900111, 900001, 900901, 1, 0, 0, '', 2, '2026-09-07 10:00:00', '2026-09-07 10:00:00'),
  -- Paciente que no está en la cartera del médico 900900: para `403 sin_permiso`.
  (900401, 900004, 900900, 1, 0, 0, '', 2, '2026-09-08 10:00:00', '2026-09-08 10:00:00');

INSERT INTO antecedentes_personales (id, consulta_id, paciente_id, numero, internaciones, enfermedad_actual, alergias, alergia_detalle,
    qx, qx_detalle, traumatismos, traumatismos_detalle, transfusiones, transfusiones_detalle, otro, otro_detalle, activo, created_at, updated_at) VALUES
  (900401, 900101, 900001, 1, 2, 'Bronquiolitis de prueba', 1, 'Penicilina (inventado)', 2, '', 2, '', 2, '', 2, '', 1, '2026-01-05 10:05:00', '2026-01-05 10:05:00'),
  (900402, 900102, 900001, 2, 2, '', 0, '', 1, 'Hernia inguinal de prueba', 2, '', 2, '', 2, '', 1, '2026-02-05 10:05:00', '2026-02-05 10:05:00'),
  (900403, 900103, 900001, 3, 1, '', 2, '', 2, '', 1, 'Fractura de prueba | con barra\ny salto de línea', 2, '', 2, '', 1, '2026-03-05 10:05:00', '2026-03-05 10:05:00'),
  (900404, 900104, 900001, 4, 2, '', 2, '', 2, '', 2, '', 1, 'Transfusión de prueba', 2, '', 1, '2026-04-05 10:05:00', '2026-04-05 10:05:00'),
  (900405, 900105, 900001, 5, 2, 'Otitis de prueba', 2, '', 2, '', 2, '', 2, '', 1, 'Otro de prueba: ñandú, acentuación', 1, '2026-05-05 10:05:00', '2026-05-05 10:05:00'),
  (900406, 900106, 900001, 6, 2, '', 1, 'Polen (inventado)', 2, '', 2, '', 2, '', 2, '', 1, '2026-06-05 10:05:00', '2026-06-05 10:05:00'),
  (900407, 900107, 900001, 7, 2, '', 2, '', 0, '', 2, '', 2, '', 2, '', 1, '2026-07-05 10:05:00', '2026-07-05 10:05:00'),
  (900408, 900108, 900001, 8, 2, 'Control sin novedades (prueba)', 2, '', 2, '', 2, '', 2, '', 2, '', 1, '2026-08-05 10:05:00', '2026-08-05 10:05:00'),
  -- Alta vieja de la app en la consulta abierta: número 0.
  (900409, 900109, 900001, 0, 2, '', 1, 'Alta de la app sin número (prueba)', 2, '', 2, '', 2, '', 2, '', 1, '2026-09-05 10:05:00', '2026-09-05 10:05:00'),
  -- Ítem de una consulta borrada: la web no lo cuenta.
  (900410, 900110, 900001, 5, 2, 'De consulta borrada (prueba)', 2, '', 2, '', 2, '', 2, '', 2, '', 1, '2026-09-06 10:05:00', '2026-09-06 10:05:00'),
  -- Numeración rota del paciente 900002: 1, 2, 2, 5.
  (900411, 900201, 900002, 1, 2, 'Ítem uno (prueba)', 2, '', 2, '', 2, '', 2, '', 2, '', 1, '2026-01-10 10:05:00', '2026-01-10 10:05:00'),
  (900412, 900202, 900002, 2, 2, 'Ítem dos (prueba)', 2, '', 2, '', 2, '', 2, '', 2, '', 1, '2026-02-10 10:05:00', '2026-02-10 10:05:00'),
  (900413, 900203, 900002, 2, 2, 'Ítem dos repetido (prueba)', 2, '', 2, '', 2, '', 2, '', 2, '', 1, '2026-03-10 10:05:00', '2026-03-10 10:05:00'),
  (900414, 900204, 900002, 5, 2, 'Ítem cinco con hueco (prueba)', 2, '', 2, '', 2, '', 2, '', 2, '', 1, '2026-04-10 10:05:00', '2026-04-10 10:05:00');

INSERT INTO internaciones (id, consulta_id, paciente_id, antecedentes_personales_id, numero, motivo, lugar, duracion, indicacion_alta, activo, created_at, updated_at) VALUES
  (900501, 900103, 900001, 900403, 1, 'Motivo de prueba 1', 'Lugar de prueba', '3 días', 'Alta de prueba', 1, '2026-03-05 10:10:00', '2026-03-05 10:10:00'),
  (900502, 900103, 900001, 900403, 2, 'Motivo de prueba 2', 'Otro lugar de prueba', '1 semana', '', 1, '2026-03-05 10:11:00', '2026-03-05 10:11:00');

INSERT INTO antecedentes_familiares (id, consulta_id, paciente_id, hta, hta_detalle, dbt, dbt_detalle, asma, asma_detalle, alergia, alergia_detalle,
    enf_cv, enf_cv_detalle, muerte_subita, muerte_subita_detalle, enf_celiaca, enf_celiaca_detalle, enf_tiroideas, enf_tiroideas_detalle,
    enf_neurologicas, enf_neurologicas_detalle, convulsion_febril, convulsion_febril_detalle, enf_psiquiatrica, enf_psiquiatrica_detalle,
    enf_oh, enf_oh_detalle, tabaquismo, tabaquismo_detalle, otro, otro_detalle, nota, activo, created_at, updated_at) VALUES
  -- Ficha vieja.
  (900601, 900101, 900001, 1, 'Abuela (prueba)', 2, '', 2, '', 2, '', 2, '', 2, '', 2, '', 2, '', 2, '', 2, '', 2, '', 2, '', 2, '', 2, '',
      'Nota vieja de prueba', 1, '2026-01-05 10:06:00', '2026-01-05 10:06:00'),
  -- Ficha vigente que muestra la web (activo = 1, mayor id antes de la parcial).
  (900602, 900105, 900001, 1, 'Abuela (prueba)', 1, 'Tío materno (prueba)', 0, '', 2, '', 2, '', 2, '', 2, '', 2, '', 2, '', 2, '', 2, '', 2, '', 2, '', 2, '',
      'Nota vigente de prueba:\nsegunda línea | con barra', 1, '2026-05-05 10:06:00', '2026-05-05 10:06:00'),
  -- Ficha parcial que deja hoy la app al tocar una casilla en una consulta nueva: el resto en 2 y la nota vacía.
  (900603, 900109, 900001, 2, '', 2, '', 1, 'Hermano (prueba)', 2, '', 2, '', 2, '', 2, '', 2, '', 2, '', 2, '', 2, '', 2, '', 2, '', 2, '',
      '', 1, '2026-09-05 10:06:00', '2026-09-05 10:06:00');

COMMIT;
