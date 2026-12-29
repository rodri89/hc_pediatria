-- Conteos y CHECKSUM de las tablas que tocan las specs 011 y 012, para comparar antes y después de cada prueba.
-- Solo lectura. Uso:  mysql --defaults-extra-file=<cnf> <base> < database/salud360_t011/conteos.sql

SELECT 'pacientes' AS tabla, COUNT(*) AS filas FROM pacientes
UNION ALL SELECT 'consultas', COUNT(*) FROM consultas
UNION ALL SELECT 'antecedentes_personales', COUNT(*) FROM antecedentes_personales
UNION ALL SELECT 'antecedentes_familiares', COUNT(*) FROM antecedentes_familiares
UNION ALL SELECT 'internaciones', COUNT(*) FROM internaciones
UNION ALL SELECT 'users', COUNT(*) FROM users
UNION ALL SELECT 'medico_pacientes', COUNT(*) FROM medico_pacientes
UNION ALL SELECT 'salud360_token_cache', COUNT(*) FROM salud360_token_cache
UNION ALL SELECT 'desarrollo_madurativos', COUNT(*) FROM desarrollo_madurativos
UNION ALL SELECT 'desarrollo_madurativo_pacientes', COUNT(*) FROM desarrollo_madurativo_pacientes;

CHECKSUM TABLE pacientes, consultas, antecedentes_personales, antecedentes_familiares, internaciones, users,
    medico_pacientes, salud360_token_cache, desarrollo_madurativos, desarrollo_madurativo_pacientes;
