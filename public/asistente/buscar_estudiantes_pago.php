<?php
require_once __DIR__ . '/../../app/bootstrap.php';
require_once __DIR__ . '/../../app/auth.php';

require_auth(['asistente', 'director', 'hiperadmin', 'administrador']);
require_any_permission(['p_cobrar', 'p_estudiantes', 'p_matricular']);
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

$term = $_GET['q'] ?? '';
$term = is_string($term) ? trim($term) : '';
if (strlen($term) < 2) {
    echo '[]';
    exit;
}

$stmt = $pdo->prepare(
    "SELECT m.id AS matricula_id, a.id AS estudiante_id, a.dni,
            a.apellido_paterno, a.apellido_materno, a.nombres,
            CONCAT_WS(' ', a.nombres, a.apellido_paterno, a.apellido_materno) AS nombre
     FROM matricula m
     JOIN (
         SELECT estudiante_id, MAX(id) AS max_mid
         FROM matricula
         WHERE estado = 'Activa'
         GROUP BY estudiante_id
     ) lm ON lm.max_mid = m.id
     JOIN estudiante a ON a.id = m.estudiante_id
     LEFT JOIN responsable resp ON resp.id = m.apoderado_principal_id
     WHERE m.estado = 'Activa'
       AND (
           CONCAT_WS(' ', a.dni, a.nombres, a.apellido_paterno, a.apellido_materno) LIKE :term
           OR CONCAT_WS(' ', a.apellido_paterno, a.apellido_materno, a.nombres) LIKE :term
           OR (resp.id IS NOT NULL AND (
               CONCAT_WS(' ', resp.dni, resp.nombres, resp.apellido_paterno, resp.apellido_materno) LIKE :term
               OR CONCAT_WS(' ', resp.apellido_paterno, resp.apellido_materno, resp.nombres) LIKE :term
           ))
           OR EXISTS (
               SELECT 1 FROM estudiante_responsable er
               JOIN responsable r ON r.id = er.responsable_id
               WHERE er.estudiante_id = a.id
                 AND (
                     r.dni LIKE :term
                     OR CONCAT_WS(' ', r.nombres, r.apellido_paterno, r.apellido_materno) LIKE :term
                     OR CONCAT_WS(' ', r.apellido_paterno, r.apellido_materno, r.nombres) LIKE :term
                 )
           )
       )
     ORDER BY LOWER(TRIM(a.apellido_paterno)) ASC,
              LOWER(TRIM(COALESCE(a.apellido_materno, ''))) ASC,
              LOWER(TRIM(a.nombres)) ASC
     LIMIT 20"
);
$stmt->execute(['term' => '%' . $term . '%']);
echo json_encode($stmt->fetchAll(), JSON_UNESCAPED_UNICODE);
