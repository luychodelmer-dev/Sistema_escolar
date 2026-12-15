<?php
require_once __DIR__ . '/../../app/bootstrap.php';
require_once __DIR__ . '/../../app/auth.php';
require_once __DIR__ . '/../../app/header.php';
require_once __DIR__ . '/../../app/services/persona_service.php';
require_once __DIR__ . '/../../app/services/calificaciones_service.php';

asegurar_esquema_personas_y_docentes($pdo);
require_auth(['asistente', 'profesor', 'director', 'hiperadmin', 'administrador']);
require_permission('p_asistencias');

$esProfesor = strtolower((string) ($_SESSION['rol'] ?? '')) === 'profesor';
$uidActual = (int) ($_SESSION['user_id'] ?? 0);

// AJAX para selectores en cascada respetando asignación de cursos al docente
if (isset($_GET['ajax']) && in_array($_GET['ajax'], ['grados', 'secciones', 'cursos'], true)) {
    header('Content-Type: application/json; charset=utf-8');
    $parentId = filter_var($_GET['id'] ?? '', FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);

    if ($_GET['ajax'] === 'grados') {
        if ($parentId !== false) {
            $stmt = $pdo->prepare('SELECT id, nombre FROM grado WHERE nivel_id = :id AND activo = TRUE ORDER BY numero');
            $stmt->execute(['id' => $parentId]);
            echo json_encode($stmt->fetchAll(), JSON_UNESCAPED_UNICODE);
        } else {
            $stmt = $pdo->query(
                "SELECT g.id, CONCAT(n.nombre, ' - ', g.nombre) AS nombre
                 FROM grado g
                 JOIN nivel n ON n.id = g.nivel_id
                 WHERE g.activo = TRUE
                 ORDER BY n.id, g.numero"
            );
            echo json_encode($stmt->fetchAll(), JSON_UNESCAPED_UNICODE);
        }
        exit;
    }

    if ($parentId === false) {
        exit('[]');
    }

    if ($_GET['ajax'] === 'secciones') {
        $stmt = $pdo->prepare(
            'SELECT DISTINCT s.id, s.nombre
             FROM grado_seccion gs
             JOIN seccion s ON s.id = gs.seccion_id
             WHERE gs.grado_id = :id AND gs.activo = TRUE AND s.activo = TRUE
             ORDER BY s.nombre'
        );
        $stmt->execute(['id' => $parentId]);
        echo json_encode($stmt->fetchAll(), JSON_UNESCAPED_UNICODE);
        exit;
    }

    if ($_GET['ajax'] === 'cursos') {
        $gradoStmt = $pdo->prepare(
            'SELECT g.id, g.nombre AS grado_nombre, n.nombre AS nivel_nombre
             FROM grado g
             JOIN nivel n ON n.id = g.nivel_id
             WHERE g.id = :id'
        );
        $gradoStmt->execute(['id' => $parentId]);
        $gInfo = $gradoStmt->fetch();
        if (!$gInfo) {
            exit('[]');
        }
        $search1 = $gInfo['nivel_nombre'] . ' - ' . $gInfo['grado_nombre'];
        $search2 = '%' . $gInfo['nivel_nombre'] . '%' . $gInfo['grado_nombre'] . '%';
        $sqlCurso = 'SELECT id, nombre, grado FROM curso WHERE activo = TRUE AND (grado LIKE :s1 OR grado LIKE :s2)';
        $paramsCurso = ['s1' => $search1, 's2' => $search2];
        if ($esProfesor) {
            $sqlCurso .= ' AND profesor_id = :prof_id';
            $paramsCurso['prof_id'] = $uidActual;
        }
        $sqlCurso .= ' ORDER BY nombre';
        $cStmt = $pdo->prepare($sqlCurso);
        $cStmt->execute($paramsCurso);
        echo json_encode($cStmt->fetchAll(), JSON_UNESCAPED_UNICODE);
        exit;
    }
}

$csrfToken = $_SESSION['csrf_token'] ??= bin2hex(random_bytes(32));

// Catálogos
if ($esProfesor) {
    $cAllStmt = $pdo->prepare('SELECT id, nombre, grado, profesor_id FROM curso WHERE activo = TRUE AND profesor_id = :prof_id ORDER BY grado, nombre');
    $cAllStmt->execute(['prof_id' => $uidActual]);
    $cursos = $cAllStmt->fetchAll();
} else {
    $cursos = $pdo->query('SELECT id, nombre, grado, profesor_id FROM curso WHERE activo = TRUE ORDER BY grado, nombre')->fetchAll();
}

$niveles = $pdo->query('SELECT id, nombre FROM nivel ORDER BY id')->fetchAll();
$gradosDb = $pdo->query(
    'SELECT g.id AS grado_id, g.nombre AS grado_nombre, g.numero, n.id AS nivel_id, n.nombre AS nivel_nombre
     FROM grado g
     JOIN nivel n ON n.id = g.nivel_id
     WHERE g.activo = TRUE
     ORDER BY n.id, g.numero'
)->fetchAll();

$cursosMapeados = obtener_cursos_mapeados($cursos, $gradosDb);
$cursoIds = array_map('intval', array_column($cursos, 'id'));

// Filtros
$fechaEntrada = trim((string) (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST' ? ($_POST['fecha'] ?? '') : ($_GET['fecha'] ?? date('Y-m-d'))));
$dtCheck = DateTime::createFromFormat('!Y-m-d', $fechaEntrada);
$fecha = ($dtCheck !== false && $dtCheck->format('Y-m-d') === $fechaEntrada) ? $fechaEntrada : date('Y-m-d');

$nivelEntrada = ($_SERVER['REQUEST_METHOD'] ?? '') === 'POST' ? ($_POST['nivel_id'] ?? '') : ($_GET['nivel_id'] ?? '');
$gradoEntrada = ($_SERVER['REQUEST_METHOD'] ?? '') === 'POST' ? ($_POST['grado_id'] ?? '') : ($_GET['grado_id'] ?? '');
$seccionEntrada = ($_SERVER['REQUEST_METHOD'] ?? '') === 'POST' ? ($_POST['seccion_id'] ?? '') : ($_GET['seccion_id'] ?? '');
$cursoEntrada = ($_SERVER['REQUEST_METHOD'] ?? '') === 'POST' ? ($_POST['curso_id'] ?? '') : ($_GET['curso_id'] ?? '');

$nivelId = filter_var($nivelEntrada, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) ?: null;
$gradoId = filter_var($gradoEntrada, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) ?: null;
$seccionId = filter_var($seccionEntrada, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) ?: null;
$cursoIdRaw = filter_var($cursoEntrada, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
$cursoId = ($cursoIdRaw !== false && in_array($cursoIdRaw, $cursoIds, true)) ? $cursoIdRaw : null;

// En primera visita limpia, seleccionar primer curso del profesor (si es docente) o Primaria
if ($nivelId === null && $gradoId === null && !isset($_GET['nivel_id']) && !isset($_POST['nivel_id'])) {
    if ($esProfesor && !empty($cursosMapeados)) {
        $primero = reset($cursosMapeados);
        $nivelId = $primero['nivel_id'];
        $gradoId = $primero['grado_id'];
        $cursoId = $primero['id'];
    } else {
        foreach ($gradosDb as $g) {
            if (mb_stripos($g['nivel_nombre'], 'primaria') !== false) {
                $nivelId = (int) $g['nivel_id'];
                $gradoId = (int) $g['grado_id'];
                break;
            }
        }
        if (!$gradoId && !empty($gradosDb)) {
            $nivelId = (int) $gradosDb[0]['nivel_id'];
            $gradoId = (int) $gradosDb[0]['grado_id'];
        }
    }
} elseif ($gradoId !== null && $nivelId === null) {
    foreach ($gradosDb as $g) {
        if ((int) $g['grado_id'] === $gradoId) {
            $nivelId = (int) $g['nivel_id'];
            break;
        }
    }
}

// Grados disponibles según nivel
if ($nivelId !== null) {
    $gStmt = $pdo->prepare('SELECT id, nombre, numero FROM grado WHERE nivel_id = :nid AND activo = TRUE ORDER BY numero');
    $gStmt->execute(['nid' => $nivelId]);
    $gradosDisponibles = $gStmt->fetchAll();
} else {
    $gradosDisponibles = $pdo->query(
        "SELECT g.id, CONCAT(n.nombre, ' - ', g.nombre) AS nombre, g.numero
         FROM grado g
         JOIN nivel n ON n.id = g.nivel_id
         WHERE g.activo = TRUE
         ORDER BY n.id, g.numero"
    )->fetchAll();
}
if ($gradoId !== null && !in_array($gradoId, array_map('intval', array_column($gradosDisponibles, 'id')), true)) {
    $gradoId = null;
}

// Secciones disponibles según grado
$seccionesDisponibles = [];
if ($gradoId !== null) {
    $sStmt = $pdo->prepare(
        'SELECT DISTINCT s.id, s.nombre
         FROM grado_seccion gs
         JOIN seccion s ON s.id = gs.seccion_id
         WHERE gs.grado_id = :gid AND gs.activo = TRUE AND s.activo = TRUE
         ORDER BY s.nombre'
    );
    $sStmt->execute(['gid' => $gradoId]);
    $seccionesDisponibles = $sStmt->fetchAll();
    if ($seccionId !== null && !in_array($seccionId, array_map('intval', array_column($seccionesDisponibles, 'id')), true)) {
        $seccionId = null;
    }
} else {
    $seccionId = null;
}

// Cursos disponibles según grado seleccionado
$cursosDisponibles = [];
if ($gradoId !== null) {
    $gradoActual = null;
    foreach ($gradosDb as $g) {
        if ((int) $g['grado_id'] === $gradoId) {
            $gradoActual = $g;
            break;
        }
    }
    if ($gradoActual) {
        $search1 = $gradoActual['nivel_nombre'] . ' - ' . $gradoActual['grado_nombre'];
        $search2 = '%' . $gradoActual['nivel_nombre'] . '%' . $gradoActual['grado_nombre'] . '%';
        $sqlC = 'SELECT id, nombre, grado FROM curso WHERE activo = TRUE AND (grado LIKE :s1 OR grado LIKE :s2)';
        $pC = ['s1' => $search1, 's2' => $search2];
        if ($esProfesor) {
            $sqlC .= ' AND profesor_id = :prof_id';
            $pC['prof_id'] = $uidActual;
        }
        $sqlC .= ' ORDER BY nombre';
        $cStmt = $pdo->prepare($sqlC);
        $cStmt->execute($pC);
        $cursosDisponibles = $cStmt->fetchAll();
    }
    $cDispIds = array_map('intval', array_column($cursosDisponibles, 'id'));
    if ($cursoId === null || !in_array($cursoId, $cDispIds, true)) {
        $cursoId = $cDispIds[0] ?? null;
    }
} else {
    $cursoId = null;
}

$error = '';
$mensaje = '';
$estadosValidos = ['Presente', 'Tardanza', 'Falta', 'Justificada'];

if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    $submittedToken = (string) ($_POST['csrf_token'] ?? '');
    if (!hash_equals($csrfToken, $submittedToken)) {
        $error = 'Sesión de formulario inválida. Recarga la página e inténtalo nuevamente.';
    } elseif ($cursoId === null) {
        $error = 'Selecciona un curso válido al que tengas acceso.';
    } else {
        $estadosPost = $_POST['estados'] ?? [];
        $obsPost = $_POST['observaciones'] ?? [];
        if (!is_array($estadosPost)) {
            $error = 'No se recibieron estados de asistencia válidos.';
        } else {
            $sqlChkMat = "SELECT m.id
                          FROM matricula m
                          JOIN grado_seccion gs ON gs.id = m.grado_seccion_id
                          WHERE m.estado = 'Activa' AND gs.grado_id = :gid";
            $chkParams = ['gid' => $gradoId];
            if ($seccionId !== null) {
                $sqlChkMat .= ' AND gs.seccion_id = :sid';
                $chkParams['sid'] = $seccionId;
            }
            $chkStmt = $pdo->prepare($sqlChkMat);
            $chkStmt->execute($chkParams);
            $matriculasActivas = array_fill_keys(array_map('intval', $chkStmt->fetchAll(PDO::FETCH_COLUMN)), true);

            $guardarLista = [];
            $eliminarLista = [];
            foreach ($estadosPost as $midRaw => $estadoRaw) {
                $mid = filter_var($midRaw, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
                if ($mid === false || !isset($matriculasActivas[$mid])) {
                    $error = 'Se detectó una matrícula inválida o inactiva.';
                    break;
                }
                $estadoVal = trim((string) $estadoRaw);
                if ($estadoVal === '') {
                    $eliminarLista[] = $mid;
                    continue;
                }
                if (!in_array($estadoVal, $estadosValidos, true)) {
                    $error = "Estado de asistencia inválido: {$estadoVal}.";
                    break;
                }
                $obsVal = mb_substr(trim((string) ($obsPost[$midRaw] ?? '')), 0, 250, 'UTF-8');
                $guardarLista[$mid] = [
                    'estado' => $estadoVal,
                    'obs' => $obsVal !== '' ? $obsVal : null,
                ];
            }

            if ($error === '') {
                try {
                    $pdo->beginTransaction();
                    $sqlUpsertAsist = db_is_pgsql($pdo)
                        ? 'INSERT INTO asistencia (matricula_id, curso_id, fecha, estado, observacion, registrado_por)
                           VALUES (:mid, :cid, :fecha, :estado, :obs, :reg)
                           ON CONFLICT (matricula_id, curso_id, fecha)
                           DO UPDATE SET
                               estado = EXCLUDED.estado,
                               observacion = EXCLUDED.observacion,
                               registrado_por = EXCLUDED.registrado_por,
                               actualizado_en = CURRENT_TIMESTAMP'
                        : 'INSERT INTO asistencia (matricula_id, curso_id, fecha, estado, observacion, registrado_por)
                           VALUES (:mid, :cid, :fecha, :estado, :obs, :reg)
                           ON DUPLICATE KEY UPDATE
                               estado = VALUES(estado),
                               observacion = VALUES(observacion),
                               registrado_por = VALUES(registrado_por),
                               actualizado_en = CURRENT_TIMESTAMP';
                    $upsert = $pdo->prepare($sqlUpsertAsist);
                    foreach ($guardarLista as $mid => $item) {
                        $upsert->execute([
                            'mid' => $mid,
                            'cid' => $cursoId,
                            'fecha' => $fecha,
                            'estado' => $item['estado'],
                            'obs' => $item['obs'],
                            'reg' => $uidActual ?: null,
                        ]);
                    }
                    if (!empty($eliminarLista)) {
                        $del = $pdo->prepare('DELETE FROM asistencia WHERE matricula_id = :mid AND curso_id = :cid AND fecha = :fecha');
                        foreach ($eliminarLista as $mid) {
                            $del->execute(['mid' => $mid, 'cid' => $cursoId, 'fecha' => $fecha]);
                        }
                    }
                    $pdo->commit();
                    registrar_auditoria('guardar_asistencia', "Registró " . count($guardarLista) . " asistencias para curso ID {$cursoId} el {$fecha}.");
                    $mensaje = 'Asistencia del ' . date('d/m/Y', strtotime($fecha)) . ' guardada correctamente (' . count($guardarLista) . ' registro(s)).';
                } catch (Throwable $e) {
                    if ($pdo->inTransaction()) {
                        $pdo->rollBack();
                    }
                    error_log('Error al guardar asistencia: ' . $e->getMessage());
                    $error = 'No se pudo guardar la asistencia. Inténtalo nuevamente.';
                }
            }
        }
    }
}

// Alumnos del aula y asistencias del día
$alumnos = [];
$asistenciaActual = [];
$fechasRecientes = [];

if ($cursoId !== null && $gradoId !== null) {
    $conds = ["m.estado = 'Activa'", 'gs.grado_id = :grado_id'];
    $qParams = ['grado_id' => $gradoId];
    if ($nivelId !== null) {
        $conds[] = 'm.nivel_id = :nivel_id';
        $qParams['nivel_id'] = $nivelId;
    }
    if ($seccionId !== null) {
        $conds[] = 'gs.seccion_id = :seccion_id';
        $qParams['seccion_id'] = $seccionId;
    }

    $stStmt = $pdo->prepare(
        "SELECT m.id AS matricula_id, e.dni, e.sexo, e.apellido_paterno, e.apellido_materno, e.nombres,
                n.nombre AS nivel, g.nombre AS grado, s.nombre AS seccion
         FROM matricula m
         JOIN estudiante e ON e.id = m.estudiante_id
         JOIN grado_seccion gs ON gs.id = m.grado_seccion_id
         LEFT JOIN nivel n ON n.id = m.nivel_id
         LEFT JOIN grado g ON g.id = gs.grado_id
         LEFT JOIN seccion s ON s.id = gs.seccion_id
         WHERE " . implode(' AND ', $conds) . "
         ORDER BY LOWER(TRIM(e.apellido_paterno)), LOWER(TRIM(COALESCE(e.apellido_materno, ''))), LOWER(TRIM(e.nombres))"
    );
    $stStmt->execute($qParams);
    $alumnos = $stStmt->fetchAll();

    $asStmt = $pdo->prepare('SELECT matricula_id, estado, observacion FROM asistencia WHERE curso_id = :cid AND fecha = :fecha');
    $asStmt->execute(['cid' => $cursoId, 'fecha' => $fecha]);
    foreach ($asStmt->fetchAll() as $row) {
        $asistenciaActual[(int) $row['matricula_id']] = [
            'estado' => $row['estado'],
            'observacion' => $row['observacion'] ?? '',
        ];
    }

    $recStmt = $pdo->prepare(
        'SELECT fecha, COUNT(*) AS total
         FROM asistencia
         WHERE curso_id = :cid
         GROUP BY fecha
         ORDER BY fecha DESC
         LIMIT 6'
    );
    $recStmt->execute(['cid' => $cursoId]);
    $fechasRecientes = $recStmt->fetchAll();
}

$conteos = ['Presente' => 0, 'Tardanza' => 0, 'Falta' => 0, 'Justificada' => 0];
foreach ($alumnos as $al) {
    $est = $asistenciaActual[(int) $al['matricula_id']]['estado'] ?? '';
    if (isset($conteos[$est])) {
        $conteos[$est]++;
    }
}
?>
<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Control de Asistencia - Sistema Escolar</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet">
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.min.css">
    <link rel="stylesheet" href="../assets/css/app.css">
    <link rel="stylesheet" href="../assets/css/asistencia.css">
</head>
<body>
<?php render_app_header(panel_home_path(), 'logout.php', 'asistencia'); ?>

<main class="container-fluid py-4">
    <section class="asistencia-hero mb-4">
        <div class="d-flex flex-wrap justify-content-between align-items-center gap-3">
            <div>
                <h1 class="h3 fw-bold mb-1 d-flex align-items-center gap-2">
                    <i class="bi bi-calendar2-check-fill text-info"></i> Control de Asistencia por Curso
                </h1>
                <p class="mb-0 text-white-50 small">
                    <?= $esProfesor ? 'Visualizas únicamente los cursos que tienes asignados en el sistema.' : 'Registro diario de asistencia estudiantil (Presente, Tardanza, Falta, Justificada).' ?>
                </p>
            </div>
            <span class="badge bg-white bg-opacity-10 border border-white border-opacity-25 px-3 py-2 fs-6">
                <i class="bi bi-calendar-event me-1"></i> <?= date('d/m/Y', strtotime($fecha)) ?>
            </span>
        </div>
    </section>

    <?php if ($error): ?>
        <div class="alert alert-danger shadow-sm"><?= htmlspecialchars($error) ?></div>
    <?php elseif ($mensaje): ?>
        <div class="alert alert-success shadow-sm"><?= htmlspecialchars($mensaje) ?></div>
    <?php endif; ?>

    <?php if ($esProfesor && empty($cursos)): ?>
        <div class="alert alert-warning shadow-sm">
            <i class="bi bi-exclamation-triangle-fill me-2"></i>
            Todavía no tienes cursos asignados. Solicita a Dirección o Secretaría que te asignen tus cursos en <strong>Cursos y Periodos</strong>.
        </div>
    <?php endif; ?>

    <section class="card border-0 shadow-sm mb-4" style="border-radius: 14px;">
        <div class="card-body p-4">
            <form method="GET" class="row g-3 align-items-end">
                <div class="col-md-2">
                    <label class="form-label small fw-semibold" for="asist-fecha">Fecha</label>
                    <input type="date" class="form-control" id="asist-fecha" name="fecha" value="<?= htmlspecialchars($fecha) ?>" required>
                </div>
                <div class="col-md-2">
                    <label class="form-label small fw-semibold" for="asist-nivel">Nivel</label>
                    <select class="form-select" id="asist-nivel" name="nivel_id">
                        <option value="">Todos</option>
                        <?php foreach ($niveles as $n): ?>
                            <option value="<?= (int) $n['id'] ?>" <?= $nivelId === (int) $n['id'] ? 'selected' : '' ?>>
                                <?= htmlspecialchars($n['nombre']) ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="col-md-2">
                    <label class="form-label small fw-semibold" for="asist-grado">Grado</label>
                    <select class="form-select" id="asist-grado" name="grado_id" required>
                        <option value="">Seleccionar...</option>
                        <?php foreach ($gradosDisponibles as $g): ?>
                            <option value="<?= (int) $g['id'] ?>" <?= $gradoId === (int) $g['id'] ? 'selected' : '' ?>>
                                <?= htmlspecialchars($g['nombre']) ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="col-md-2">
                    <label class="form-label small fw-semibold" for="asist-seccion">Sección</label>
                    <select class="form-select" id="asist-seccion" name="seccion_id">
                        <option value="">Todas</option>
                        <?php foreach ($seccionesDisponibles as $s): ?>
                            <option value="<?= (int) $s['id'] ?>" <?= $seccionId === (int) $s['id'] ? 'selected' : '' ?>>
                                <?= htmlspecialchars($s['nombre']) ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="col-md-3">
                    <label class="form-label small fw-semibold" for="asist-curso">Curso</label>
                    <select class="form-select fw-semibold" id="asist-curso" name="curso_id" required>
                        <option value="">Seleccionar curso...</option>
                        <?php foreach ($cursosDisponibles as $c): ?>
                            <option value="<?= (int) $c['id'] ?>" <?= $cursoId === (int) $c['id'] ? 'selected' : '' ?>>
                                <?= htmlspecialchars($c['nombre']) ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="col-md-1">
                    <button type="submit" class="btn btn-primary w-100 fw-semibold">
                        <i class="bi bi-funnel"></i> Ir
                    </button>
                </div>
            </form>

            <?php if (!empty($fechasRecientes)): ?>
                <div class="mt-3 pt-2 border-top d-flex flex-wrap align-items-center gap-2">
                    <span class="small text-muted fw-semibold">Días recientes registrados:</span>
                    <?php foreach ($fechasRecientes as $fr): ?>
                        <a class="badge text-decoration-none <?= $fr['fecha'] === $fecha ? 'bg-primary text-white' : 'bg-light text-dark border' ?>"
                           href="asistencia.php?fecha=<?= urlencode($fr['fecha']) ?>&nivel_id=<?= (int) $nivelId ?>&grado_id=<?= (int) $gradoId ?>&seccion_id=<?= (int) $seccionId ?>&curso_id=<?= (int) $cursoId ?>">
                            <?= date('d/m/Y', strtotime($fr['fecha'])) ?> (<?= (int) $fr['total'] ?>)
                        </a>
                    <?php endforeach; ?>
                </div>
            <?php endif; ?>
        </div>
    </section>

    <div class="row g-3 mb-4">
        <div class="col-6 col-md-3">
            <div class="asistencia-kpi-card">
                <div class="asistencia-kpi-icon bg-success-subtle text-success"><i class="bi bi-check-circle-fill"></i></div>
                <div>
                    <div class="text-muted small">Presentes</div>
                    <div class="h4 fw-bold mb-0"><?= $conteos['Presente'] ?></div>
                </div>
            </div>
        </div>
        <div class="col-6 col-md-3">
            <div class="asistencia-kpi-card">
                <div class="asistencia-kpi-icon bg-warning-subtle text-warning-emphasis"><i class="bi bi-clock-fill"></i></div>
                <div>
                    <div class="text-muted small">Tardanzas</div>
                    <div class="h4 fw-bold mb-0"><?= $conteos['Tardanza'] ?></div>
                </div>
            </div>
        </div>
        <div class="col-6 col-md-3">
            <div class="asistencia-kpi-card">
                <div class="asistencia-kpi-icon bg-danger-subtle text-danger"><i class="bi bi-x-circle-fill"></i></div>
                <div>
                    <div class="text-muted small">Faltas</div>
                    <div class="h4 fw-bold mb-0"><?= $conteos['Falta'] ?></div>
                </div>
            </div>
        </div>
        <div class="col-6 col-md-3">
            <div class="asistencia-kpi-card">
                <div class="asistencia-kpi-icon bg-primary-subtle text-primary"><i class="bi bi-file-medical-fill"></i></div>
                <div>
                    <div class="text-muted small">Justificadas</div>
                    <div class="h4 fw-bold mb-0"><?= $conteos['Justificada'] ?></div>
                </div>
            </div>
        </div>
    </div>

    <section class="card border-0 shadow-sm" style="border-radius: 14px;">
        <div class="card-header bg-white py-3 px-4 border-bottom d-flex flex-wrap justify-content-between align-items-center gap-2">
            <div>
                <h2 class="h5 fw-bold mb-0 text-dark">Lista de Estudiantes (<?= count($alumnos) ?>)</h2>
                <small class="text-muted">Marca la asistencia del día y guarda los cambios.</small>
            </div>
            <?php if (!empty($alumnos) && $cursoId !== null): ?>
                <div class="d-flex flex-wrap gap-2">
                    <button type="button" class="btn btn-sm btn-outline-success fw-semibold" id="btn-todos-presente">
                        <i class="bi bi-check-all me-1"></i> Marcar todos Presente
                    </button>
                    <button type="button" class="btn btn-sm btn-outline-secondary" id="btn-limpiar-estados">
                        <i class="bi bi-eraser me-1"></i> Limpiar
                    </button>
                </div>
            <?php endif; ?>
        </div>

        <div class="card-body p-0">
            <?php if ($cursoId === null || $gradoId === null): ?>
                <div class="p-5 text-center text-muted">
                    Selecciona un grado y uno de tus cursos disponibles para pasar asistencia.
                </div>
            <?php elseif (empty($alumnos)): ?>
                <div class="p-5 text-center text-muted">
                    No se encontraron estudiantes matriculados en el aula seleccionada.
                </div>
            <?php else: ?>
                <form method="POST">
                    <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken) ?>">
                    <input type="hidden" name="fecha" value="<?= htmlspecialchars($fecha) ?>">
                    <input type="hidden" name="nivel_id" value="<?= (int) $nivelId ?>">
                    <input type="hidden" name="grado_id" value="<?= (int) $gradoId ?>">
                    <input type="hidden" name="seccion_id" value="<?= (int) $seccionId ?>">
                    <input type="hidden" name="curso_id" value="<?= (int) $cursoId ?>">

                    <div class="table-responsive">
                        <table class="table table-hover align-middle mb-0">
                            <thead class="table-light">
                                <tr>
                                    <th class="ps-4" style="width: 55px;">#</th>
                                    <th>Estudiante</th>
                                    <th style="width: 110px;">DNI</th>
                                    <th style="width: 140px;">Aula</th>
                                    <th style="width: 190px;">Asistencia</th>
                                    <th class="pe-4">Observación</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php foreach ($alumnos as $idx => $al): ?>
                                    <?php
                                    $mid = (int) $al['matricula_id'];
                                    $reg = $asistenciaActual[$mid] ?? ['estado' => '', 'observacion' => ''];
                                    $nombreCompleto = trim($al['apellido_paterno'] . ' ' . $al['apellido_materno'] . ', ' . $al['nombres']);
                                    ?>
                                    <tr>
                                        <td class="ps-4 text-muted fw-semibold"><?= $idx + 1 ?></td>
                                        <td>
                                            <span class="fw-semibold text-dark"><?= htmlspecialchars($nombreCompleto) ?></span>
                                            <?php if (!empty($al['sexo'])): ?>
                                                <span class="badge bg-light text-secondary border ms-1" style="font-size: 0.7rem;"><?= htmlspecialchars((string) $al['sexo']) ?></span>
                                            <?php endif; ?>
                                        </td>
                                        <td class="font-monospace small text-muted"><?= htmlspecialchars((string) $al['dni']) ?></td>
                                        <td class="small text-muted"><?= htmlspecialchars(trim(($al['grado'] ?? '') . ' "' . ($al['seccion'] ?? '') . '"')) ?></td>
                                        <td>
                                            <select class="form-select form-select-sm estado-select-asistencia" name="estados[<?= $mid ?>]">
                                                <option value="">-- Sin marcar --</option>
                                                <?php foreach ($estadosValidos as $optEstado): ?>
                                                    <option value="<?= $optEstado ?>" <?= $reg['estado'] === $optEstado ? 'selected' : '' ?>>
                                                        <?= $optEstado ?>
                                                    </option>
                                                <?php endforeach; ?>
                                            </select>
                                        </td>
                                        <td class="pe-4">
                                            <input type="text" class="form-control form-control-sm" name="observaciones[<?= $mid ?>]"
                                                   maxlength="250" placeholder="Opcional (ej. certificado médico)"
                                                   value="<?= htmlspecialchars((string) $reg['observacion']) ?>">
                                        </td>
                                    </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>

                    <div class="p-3 px-4 border-top bg-light d-flex justify-content-end">
                        <button type="submit" class="btn btn-primary px-4 fw-semibold d-inline-flex align-items-center gap-2">
                            <i class="bi bi-save2"></i> Guardar Asistencia del Día
                        </button>
                    </div>
                </form>
            <?php endif; ?>
        </div>
    </section>
</main>

<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/js/bootstrap.bundle.min.js"></script>
<script src="../assets/js/asistencia.js" defer></script>
</body>
</html>
