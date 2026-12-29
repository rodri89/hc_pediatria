-- Casos de los scripts de reparación (spec 011 de Salud 360, T8), encima de `cargar.sql`. TODO INVENTADO.
-- Solo para la base descartable `hc_pediatrica_t011`. `limpiar.sh` lo borra (rango de ids y pacientes 900000–900999).
-- Uso:  mysql --defaults-extra-file=<cnf> < database/salud360_t011/cargar_t8.sql
--
-- Paciente 900005 (numeración rota, D16): en consultas cerradas, ítem 1 con internación sin marca, ítem en 0 con
--   internación (la API vieja colgaba internaciones de ítems vacíos en 0), un 1 repetido y un 7 (más que la cantidad);
--   y un ítem en 0 en una consulta abierta, que el script no toca. Fichas de familiares: una completa vieja, una
--   parcial antes del despliegue y una parcial creada después (no se toca).
-- Paciente 900006: bien numerado, con una internación y el ítem sin marca: no se toca (D6, solo pacientes que se reparan).
-- Con `cargar.sql`: el paciente 900002 (1, 2, 2, 5) se repara y el 900001 (ficha 900603 parcial) se completa.

USE hc_pediatrica_t011;
SET NAMES utf8mb4;
SET SESSION sql_mode = 'ONLY_FULL_GROUP_BY,STRICT_TRANS_TABLES,NO_ZERO_IN_DATE,NO_ZERO_DATE,ERROR_FOR_DIVISION_BY_ZERO,NO_AUTO_CREATE_USER,NO_ENGINE_SUBSTITUTION';

START TRANSACTION;

INSERT INTO pacientes (id, paciente_id_tobb, nombre, apellido, dni, telefono, domicilio, mail, fecha_nacimiento, obra_social,
    numero_afiliado, obra_social_plan, obra_social_foto, sexo, nombre_padre, nombre_madre, cantidad_hermanos, localidad, activo,
    created_at, updated_at) VALUES
  (900005, 0, 'Prueba', 'T011 Para Reparar', 99011005, '', '', '', '2020-02-02', '', '', '', '', 'F', '', '', 0, '', 1, '2026-01-01 10:00:00', '2026-01-01 10:00:00'),
  (900006, 0, 'Prueba', 'T011 Bien Numerado', 99011006, '', '', '', '2021-06-06', '', '', '', '', 'M', '', '', 0, '', 1, '2026-01-01 10:00:00', '2026-01-01 10:00:00');

INSERT INTO consultas (id, paciente_id, medico_id, tipo_consulta, es_foto, edad_paciente, edad_mostrar, activo, created_at, updated_at) VALUES
  (900501, 900005, 900900, 1, 0, 0, '', 1, '2026-01-10 10:00:00', '2026-01-10 10:00:00'),
  (900502, 900005, 900900, 1, 0, 0, '', 1, '2026-03-10 10:00:00', '2026-03-10 10:00:00'),
  (900503, 900005, 900900, 1, 0, 0, '', 1, '2026-05-10 10:00:00', '2026-05-10 10:00:00'),
  (900504, 900005, 900900, 1, 0, 0, '', 1, '2026-11-01 10:00:00', '2026-11-01 10:00:00'),
  (900505, 900005, 900900, 1, 0, 0, '', 2, '2026-12-29 10:00:00', '2026-12-29 10:00:00'),
  (900506, 900006, 900900, 1, 0, 0, '', 1, '2026-04-04 10:00:00', '2026-04-04 10:00:00');

INSERT INTO antecedentes_personales (id, consulta_id, paciente_id, numero, internaciones, enfermedad_actual, alergias, alergia_detalle,
    qx, qx_detalle, traumatismos, traumatismos_detalle, transfusiones, transfusiones_detalle, otro, otro_detalle, activo, created_at, updated_at) VALUES
  (900431, 900501, 900005, 1, 2, 'Ítem uno (prueba)', 2, '', 2, '', 2, '', 2, '', 2, '', 1, '2026-01-10 10:05:00', '2026-01-10 10:05:00'),
  (900432, 900502, 900005, 0, 2, '', 2, '', 2, '', 2, '', 2, '', 2, '', 1, '2026-03-10 10:05:00', '2026-03-10 10:05:00'),
  (900433, 900503, 900005, 1, 2, 'Uno repetido (prueba)', 2, '', 2, '', 2, '', 2, '', 2, '', 1, '2026-05-10 10:05:00', '2026-05-10 10:05:00'),
  (900434, 900504, 900005, 7, 2, 'Siete (prueba)', 2, '', 2, '', 2, '', 2, '', 2, '', 1, '2026-11-01 10:05:00', '2026-11-01 10:05:00'),
  (900435, 900505, 900005, 0, 2, '', 2, '', 2, '', 2, '', 2, '', 2, '', 1, '2026-12-29 10:05:00', '2026-12-29 10:05:00'),
  (900436, 900506, 900006, 1, 0, 'Bien numerado (prueba)', 2, '', 2, '', 2, '', 2, '', 2, '', 1, '2026-04-04 10:05:00', '2026-04-04 10:05:00');

INSERT INTO internaciones (id, consulta_id, paciente_id, antecedentes_personales_id, numero, motivo, lugar, duracion, indicacion_alta, activo, created_at, updated_at) VALUES
  (900531, 900501, 900005, 900431, 1, 'Motivo (prueba)', 'Lugar (prueba)', '1 día', '', 1, '2026-01-10 10:10:00', '2026-01-10 10:10:00'),
  (900532, 900502, 900005, 900432, 1, 'Colgada de un ítem en 0 (prueba)', 'Lugar (prueba)', '2 días', '', 1, '2026-03-10 10:10:00', '2026-03-10 10:10:00'),
  (900533, 900506, 900006, 900436, 1, 'Sin marca (prueba)', 'Lugar (prueba)', '3 días', '', 1, '2026-04-04 10:10:00', '2026-04-04 10:10:00');

INSERT INTO antecedentes_familiares (id, consulta_id, paciente_id, hta, hta_detalle, dbt, dbt_detalle, asma, asma_detalle, alergia, alergia_detalle,
    enf_cv, enf_cv_detalle, muerte_subita, muerte_subita_detalle, enf_celiaca, enf_celiaca_detalle, enf_tiroideas, enf_tiroideas_detalle,
    enf_neurologicas, enf_neurologicas_detalle, convulsion_febril, convulsion_febril_detalle, enf_psiquiatrica, enf_psiquiatrica_detalle,
    enf_oh, enf_oh_detalle, tabaquismo, tabaquismo_detalle, otro, otro_detalle, nota, activo, created_at, updated_at) VALUES
  -- Completa, como las guarda la web: ninguna casilla en 2.
  (900611, 900501, 900005, 1, 'Madre (prueba)', 0, '', 0, '', 0, '', 0, '', 0, '', 0, '', 0, '', 0, '', 0, '', 0, '', 0, '', 0, '', 1, 'Primo \'segundo\' (prueba)',
      'Nota de la ficha completa (prueba)', 1, '2026-01-10 10:06:00', '2026-01-10 10:06:00'),
  -- Parcial antes del despliegue: solo dbt cargado por la app.
  (900612, 900504, 900005, 2, '', 1, 'Abuelo (prueba)', 2, '', 2, '', 2, '', 2, '', 2, '', 2, '', 2, '', 2, '', 2, '', 2, '', 2, '', 2, '',
      '', 1, '2026-11-01 10:06:00', '2026-11-01 10:06:00'),
  -- Parcial creada después del despliegue (2026-12-28): no se toca.
  (900613, 900505, 900005, 2, '', 2, '', 1, 'Hermana (prueba)', 2, '', 2, '', 2, '', 2, '', 2, '', 2, '', 2, '', 2, '', 2, '', 2, '', 2, '',
      '', 1, '2026-12-29 10:06:00', '2026-12-29 10:06:00');

COMMIT;
