-- Cuántos médicos quedarían afuera de la app con la licencia de la spec 008 de Salud 360 (la misma regla que la web:
-- manda la fila de menor id; sin fila o inactiva = vencida; vencida por fecha si vence antes de hoy en Argentina).
-- SOLO LECTURA y SOLO CONTEOS: no devuelve nombres, mails ni ningún dato personal. Se puede correr en producción.
-- Uso:  mysql --defaults-extra-file=<cnf> <base> < database/salud360/conteo_licencias.sql

-- Hoy en Argentina (UTC-3, sin horario de verano), sin depender de la zona del servidor ni de las tablas de zonas.
SET @hoy = DATE(UTC_TIMESTAMP() - INTERVAL 3 HOUR);

SELECT
  CASE WHEN u.medico_id_tobb > 0 THEN 'vinculado a turnos' ELSE 'sin vincular' END AS medicos,
  CASE
    WHEN l.id IS NULL THEN '1 sin fila (no entra)'
    WHEN l.activo = 0 THEN '2 inactiva (no entra)'
    WHEN l.fecha_expiracion_licencia < @hoy THEN '3 vencida por fecha (no entra; la API la marca inactiva)'
    WHEN l.fecha_aviso_expiracion <= @hoy THEN '4 por vencer (entra con aviso)'
    ELSE '5 vigente (entra)'
  END AS licencia,
  COUNT(*) AS cantidad
FROM users u
LEFT JOIN medico_licencias l
  ON l.id = (SELECT MIN(l2.id) FROM medico_licencias l2 WHERE l2.medico_user_id = u.id)
WHERE u.usuario_tipo = 2 AND u.activo = 1
GROUP BY medicos, licencia
ORDER BY medicos DESC, licencia;
