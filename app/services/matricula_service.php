<?php
/**
 * Funciones compartidas para integridad del módulo de Matrículas.
 */

/**
 * Elimina de forma segura una matrícula siempre que no tenga pagos ni calificaciones registradas.
 *
 * @return array{ok: bool, error?: string, anio?: int|string}
 */
function eliminar_matricula_segura(PDO $pdo, int $matriculaId, ?int $estudianteId = null): array
{
    $sql = "SELECT m.id, m.estudiante_id, a.anio, e.nombres, e.apellido_paterno, e.apellido_materno
            FROM matricula m
            JOIN anio a ON a.id = m.anio_id
            JOIN estudiante e ON e.id = m.estudiante_id
            WHERE m.id = :id";
    $params = ['id' => $matriculaId];
    if ($estudianteId !== null) {
        $sql .= ' AND m.estudiante_id = :estudiante_id';
        $params['estudiante_id'] = $estudianteId;
    }

    $stmtM = $pdo->prepare($sql);
    $stmtM->execute($params);
    $matriculaData = $stmtM->fetch();

    if (!$matriculaData) {
        return ['ok' => false, 'error' => 'La matrícula seleccionada no existe para este estudiante.'];
    }

    $stmtPagos = $pdo->prepare('SELECT COUNT(*) FROM pago WHERE matricula_id = :id');
    $stmtPagos->execute(['id' => $matriculaId]);
    $pagosCount = (int) $stmtPagos->fetchColumn();
    if ($pagosCount > 0) {
        return [
            'ok' => false,
            'error' => "No se puede eliminar la matrícula del año {$matriculaData['anio']} porque tiene {$pagosCount} pago(s) registrado(s). Primero elimine los pagos correspondientes en el módulo de Caja.",
        ];
    }

    $stmtNotas = $pdo->prepare('SELECT COUNT(*) FROM calificacion WHERE matricula_id = :id');
    $stmtNotas->execute(['id' => $matriculaId]);
    $notasCount = (int) $stmtNotas->fetchColumn();

    $stmtRec = $pdo->prepare('SELECT COUNT(*) FROM recuperacion_academica WHERE matricula_id = :id');
    $stmtRec->execute(['id' => $matriculaId]);
    $recCount = (int) $stmtRec->fetchColumn();

    if ($notasCount > 0 || $recCount > 0) {
        return [
            'ok' => false,
            'error' => "No se puede eliminar la matrícula del año {$matriculaData['anio']} porque tiene historial académico registrado ({$notasCount} calificación(es) y {$recCount} registro(s) de recuperación).",
        ];
    }

    $pdo->beginTransaction();
    try {
        $pdo->prepare('DELETE FROM cuenta_pago WHERE matricula_id = :id')->execute(['id' => $matriculaId]);
        $pdo->prepare('DELETE FROM matricula WHERE id = :id')->execute(['id' => $matriculaId]);

        $alumnoNom = "{$matriculaData['apellido_paterno']} {$matriculaData['apellido_materno']}, {$matriculaData['nombres']}";
        registrar_auditoria(
            'eliminar_matricula',
            "Eliminó matrícula del año {$matriculaData['anio']} para el estudiante: {$alumnoNom} (ID: {$matriculaData['estudiante_id']})."
        );

        $pdo->commit();
        return ['ok' => true, 'anio' => $matriculaData['anio']];
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        error_log('Error al eliminar matrícula ID ' . $matriculaId . ': ' . $e->getMessage());
        return ['ok' => false, 'error' => 'No se pudo eliminar la matrícula por una restricción de base de datos.'];
    }
}
