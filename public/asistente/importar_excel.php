<?php
require_once __DIR__ . '/../../app/bootstrap.php';
require_once __DIR__ . '/../../app/auth.php';
require_once __DIR__ . '/../../app/header.php';
require_once __DIR__ . '/../../app/services/persona_service.php';
require_once __DIR__ . '/../../app/services/import_excel_service.php';

asegurar_esquema_personas_y_docentes($pdo);
require_auth(['asistente', 'profesor', 'director', 'hiperadmin', 'administrador']);

$catalogoCompleto = excel_criterios_catalogo();
$criteriosPermitidos = [];
foreach ($catalogoCompleto as $clave => $info) {
    if (has_permission($info['permiso'])) {
        $criteriosPermitidos[$clave] = $info;
    }
}

if (empty($criteriosPermitidos)) {
    http_response_code(403);
    exit('No tienes permisos para exportar o importar registros en Excel.');
}

$csrfToken = $_SESSION['csrf_token'] ??= bin2hex(random_bytes(32));
$criterio = (string) ($_POST['criterio'] ?? $_GET['criterio'] ?? array_key_first($criteriosPermitidos));
if (!isset($criteriosPermitidos[$criterio])) {
    $criterio = (string) array_key_first($criteriosPermitidos);
}

// Descarga directa de plantilla o exportación pre-llenada (.xlsx)
if (isset($_GET['descargar'])) {
    $descargarCriterio = (string) ($_GET['criterio'] ?? $criterio);
    if (!isset($criteriosPermitidos[$descargarCriterio])) {
        http_response_code(403);
        exit('No tienes permiso para descargar este formato.');
    }
    excel_descargar_plantilla($pdo, $descargarCriterio, $_GET);
}

$catalogos = excel_cargar_catalogos($pdo);
$esProfesor = strtolower((string) ($_SESSION['rol'] ?? '')) === 'profesor';
$uidActual = (int) ($_SESSION['user_id'] ?? 0);
if ($esProfesor) {
    $catalogos['cursos'] = array_values(array_filter(
        $catalogos['cursos'],
        static fn (array $c): bool => (int) ($c['profesor_id'] ?? 0) === $uidActual
    ));
}
$error = '';
$mensaje = '';
$preview = null;
$importResult = null;

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $submittedToken = $_POST['csrf_token'] ?? '';
    $action = (string) ($_POST['action'] ?? '');

    if (!is_string($submittedToken) || !hash_equals($csrfToken, $submittedToken)) {
        $error = 'Solicitud inválida o sesión expirada. Recarga la página e inténtalo nuevamente.';
    } elseif ($action === 'analizar') {
        if (!isset($_FILES['archivo_excel']) || ($_FILES['archivo_excel']['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
            $error = 'Selecciona un archivo Excel (.xlsx) o CSV válido para analizar.';
        } else {
            $tmpPath = $_FILES['archivo_excel']['tmp_name'];
            $originalName = $_FILES['archivo_excel']['name'] ?? 'archivo.xlsx';
            $ext = strtolower(pathinfo($originalName, PATHINFO_EXTENSION));
            $size = (int) ($_FILES['archivo_excel']['size'] ?? 0);

            if ($size <= 0 || $size > 8 * 1024 * 1024) {
                $error = 'El archivo debe pesar menos de 8 MB y no estar vacío.';
            } elseif (!in_array($ext, ['xlsx', 'csv'], true)) {
                $error = 'Solo se admiten archivos .xlsx (Excel) o .csv.';
            } else {
                // Validar firma binaria y tipo MIME real del archivo subido
                $mimeOk = true;
                if (function_exists('finfo_open')) {
                    $finfo = finfo_open(FILEINFO_MIME_TYPE);
                    $detectedMime = $finfo ? (string) finfo_file($finfo, $tmpPath) : '';
                    if ($finfo) {
                        finfo_close($finfo);
                    }
                    $allowedMimes = $ext === 'xlsx'
                        ? ['application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', 'application/zip', 'application/octet-stream']
                        : ['text/plain', 'text/csv', 'application/csv', 'application/vnd.ms-excel'];
                    if ($detectedMime !== '' && !in_array($detectedMime, $allowedMimes, true)) {
                        $mimeOk = false;
                    }
                }
                if ($mimeOk && $ext === 'xlsx') {
                    $fh = @fopen($tmpPath, 'rb');
                    $magic = $fh ? fread($fh, 4) : '';
                    if ($fh) {
                        fclose($fh);
                    }
                    if ($magic !== "PK\x03\x04") {
                        $mimeOk = false;
                    }
                }
                if (!$mimeOk) {
                    $error = 'El contenido del archivo no corresponde a un documento Excel (.xlsx) o CSV válido.';
                } else {
                    try {
                    $parsed = excel_leer_archivo($tmpPath, $ext);
                    $analisis = excel_analizar_importacion($pdo, $criterio, $parsed);
                    $previewToken = bin2hex(random_bytes(24));

                    if (db_is_pgsql($pdo)) {
                        $pdo->exec(<<<'SQL'
CREATE TABLE IF NOT EXISTS excel_import_tmp (
    token VARCHAR(64) NOT NULL PRIMARY KEY,
    usuario_id BIGINT NOT NULL,
    criterio VARCHAR(40) NOT NULL,
    archivo VARCHAR(255) NOT NULL,
    payload TEXT NOT NULL,
    expira_en TIMESTAMP NOT NULL
)
SQL);
                    } else {
                        $pdo->exec(<<<'SQL'
CREATE TABLE IF NOT EXISTS excel_import_tmp (
    token VARCHAR(64) NOT NULL PRIMARY KEY,
    usuario_id BIGINT UNSIGNED NOT NULL,
    criterio VARCHAR(40) NOT NULL,
    archivo VARCHAR(255) NOT NULL,
    payload LONGTEXT NOT NULL,
    expira_en DATETIME NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
SQL);
                    }
                    $ahoraStr = date('Y-m-d H:i:s');
                    $expiraExcel = date('Y-m-d H:i:s', time() + 30 * 60);
                    $pdo->prepare('DELETE FROM excel_import_tmp WHERE expira_en < :ahora')->execute(['ahora' => $ahoraStr]);
                    $insPreview = $pdo->prepare(
                        "INSERT INTO excel_import_tmp (token, usuario_id, criterio, archivo, payload, expira_en)
                         VALUES (:token, :uid, :criterio, :archivo, :payload, :expira_en)"
                    );
                    $insPreview->execute([
                        'token' => $previewToken,
                        'uid' => (int) ($_SESSION['user_id'] ?? 0),
                        'criterio' => $criterio,
                        'archivo' => $originalName,
                        'payload' => json_encode($analisis, JSON_UNESCAPED_UNICODE),
                        'expira_en' => $expiraExcel,
                    ]);

                    $preview = [
                        'token' => $previewToken,
                        'criterio' => $criterio,
                        'archivo' => $originalName,
                        'analisis' => $analisis,
                    ];
                    } catch (Throwable $e) {
                        error_log('Error al analizar Excel: ' . $e->getMessage());
                        $error = $e->getMessage();
                    }
                }
            }
        }
    } elseif ($action === 'confirmar') {
        $previewToken = trim((string) ($_POST['preview_token'] ?? ''));
        $stored = null;
        if (preg_match('/^[a-f0-9]{48}$/', $previewToken)) {
            try {
                $stmtPrev = $pdo->prepare(
                    'SELECT criterio, archivo, payload
                     FROM excel_import_tmp
                     WHERE token = :token
                       AND usuario_id = :uid
                       AND expira_en > CURRENT_TIMESTAMP
                     LIMIT 1'
                );
                $stmtPrev->execute([
                    'token' => $previewToken,
                    'uid' => (int) ($_SESSION['user_id'] ?? 0),
                ]);
                $prevRow = $stmtPrev->fetch();
                if ($prevRow) {
                    $decodedPayload = json_decode((string) $prevRow['payload'], true);
                    if (is_array($decodedPayload)) {
                        $stored = [
                            'criterio' => $prevRow['criterio'],
                            'archivo' => $prevRow['archivo'],
                            'analisis' => $decodedPayload,
                        ];
                    }
                }
            } catch (Throwable $e) {
                error_log('Error al recuperar preview Excel: ' . $e->getMessage());
            }
        }

        if (!$stored) {
            $error = 'La vista previa expiró o ya fue procesada. Vuelve a subir el archivo para validar.';
        } elseif (!isset($criteriosPermitidos[$stored['criterio'] ?? ''])) {
            $error = 'No tienes permisos para importar este criterio.';
        } else {
            try {
                $criterio = $stored['criterio'];
                $importResult = excel_ejecutar_importacion($pdo, $criterio, $stored['analisis']['rows'] ?? []);
                $pdo->prepare('DELETE FROM excel_import_tmp WHERE token = :token')->execute(['token' => $previewToken]);
                $mensaje = "Importación completada: {$importResult['importados']} registro(s) guardado(s) y {$importResult['omitidos']} omitido(s).";
            } catch (Throwable $e) {
                error_log('Error al ejecutar importación Excel: ' . $e->getMessage());
                $error = 'No se pudo completar la importación. Verifica el archivo e inténtalo nuevamente.';
            }
        }
    }
}

$anioDefault = (int) date('Y');
foreach ($catalogos['anios'] as $a) {
    if (!empty($a['activo'])) {
        $anioDefault = (int) $a['anio'];
        break;
    }
}
?>
<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Excel Offline (Importar y Exportar) - Sistema Escolar</title>
    <link href="https://fonts.googleapis.com/css2?family=Plus+Jakarta+Sans:wght@400;500;600;700;800&display=swap" rel="stylesheet">
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet">
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.min.css">
    <link rel="stylesheet" href="../assets/css/app.css">
    <link rel="stylesheet" href="../assets/css/importar_excel.css">
</head>
<body>
<?php render_app_header(panel_home_path(), 'logout.php', 'excel_offline'); ?>
<main class="container-fluid px-3 px-md-4 px-xl-5 py-4">
    <div class="d-flex flex-wrap align-items-center justify-content-between gap-3 mb-4">
        <div>
            <nav aria-label="breadcrumb">
                <ol class="breadcrumb mb-1 small">
                    <li class="breadcrumb-item"><a href="<?= htmlspecialchars(panel_home_path()) ?>" class="text-decoration-none text-muted"><i class="bi bi-house-door"></i> Inicio</a></li>
                    <li class="breadcrumb-item active text-primary fw-semibold" aria-current="page">Excel Offline</li>
                </ol>
            </nav>
            <h1 class="h3 fw-bold mb-1 text-dark d-flex align-items-center gap-2">
                <i class="bi bi-file-earmark-spreadsheet-fill text-success"></i>
                Registro Offline en Excel y Carga Masiva
            </h1>
            <p class="text-muted mb-0 small">Descarga formatos en Excel para llenarlos sin internet o sin luz y súbelos luego al sistema con validación previa.</p>
        </div>
        <div class="d-flex flex-wrap align-items-center gap-2">
            <a href="matriculas.php" class="btn btn-outline-primary d-inline-flex align-items-center gap-2 px-3 py-2" style="border-radius: 10px;">
                <i class="bi bi-journal-bookmark"></i> Ir a Matrículas
            </a>
            <a href="<?= htmlspecialchars(panel_home_path()) ?>" class="btn btn-outline-secondary d-inline-flex align-items-center gap-2 px-3 py-2" style="border-radius: 10px;">
                <i class="bi bi-arrow-left"></i> Volver al panel
            </a>
        </div>
    </div>

    <?php if ($mensaje !== ''): ?>
        <div class="alert alert-success d-flex align-items-center gap-2 mb-3 shadow-sm border-0">
            <i class="bi bi-check-circle-fill fs-5"></i>
            <div>
                <div class="fw-semibold"><?= htmlspecialchars($mensaje) ?></div>
                <?php if (!empty($importResult['errores'])): ?>
                    <ul class="mb-0 mt-1 small">
                        <?php foreach (array_slice($importResult['errores'], 0, 8) as $errLine): ?>
                            <li><?= htmlspecialchars($errLine) ?></li>
                        <?php endforeach; ?>
                    </ul>
                <?php endif; ?>
            </div>
        </div>
    <?php endif; ?>

    <?php if ($error !== ''): ?>
        <div class="alert alert-danger d-flex align-items-center gap-2 mb-3 shadow-sm border-0" role="alert">
            <i class="bi bi-exclamation-triangle-fill fs-5"></i>
            <div><?= htmlspecialchars($error) ?></div>
        </div>
    <?php endif; ?>

    <!-- Selector de Criterio -->
    <section class="excel-card p-4 mb-4">
        <h2 class="h6 fw-bold text-dark mb-3 d-flex align-items-center gap-2">
            <span class="step-badge">1</span> Selecciona el tipo de registro (criterio)
        </h2>
        <div class="row g-2" id="criterio-selector">
            <?php foreach ($criteriosPermitidos as $clave => $info): ?>
                <div class="col-12 col-sm-6 col-lg">
                    <a href="importar_excel.php?criterio=<?= urlencode($clave) ?>"
                       class="criterion-tile <?= $criterio === $clave ? 'active' : '' ?>"
                       data-criterio="<?= htmlspecialchars($clave) ?>">
                        <div class="criterion-icon"><i class="bi <?= htmlspecialchars($info['icono']) ?>"></i></div>
                        <div>
                            <div class="fw-bold text-dark small"><?= htmlspecialchars($info['titulo']) ?></div>
                            <div class="text-muted" style="font-size: 0.76rem; line-height: 1.25;"><?= htmlspecialchars($info['descripcion']) ?></div>
                        </div>
                    </a>
                </div>
            <?php endforeach; ?>
        </div>
    </section>

    <div class="row g-4 mb-4">
        <!-- Paso 2: Generar y descargar Excel para llenar sin conexión -->
        <div class="col-lg-6">
            <section class="excel-card p-4 h-100">
                <h2 class="h5 fw-bold text-dark mb-2 d-flex align-items-center gap-2">
                    <span class="step-badge">2</span> Descargar Formato Excel (.xlsx)
                </h2>
                <p class="text-muted small mb-3">
                    Incluye una segunda pestaña (<strong>Catalogos_Instrucciones</strong>) con los años, niveles, grados, secciones y códigos válidos para llenarlo sin conexión.
                </p>

                <form method="GET" action="importar_excel.php" class="row g-3" id="download-excel-form">
                    <input type="hidden" name="descargar" value="1">
                    <input type="hidden" name="criterio" id="download-criterio" value="<?= htmlspecialchars($criterio) ?>">

                    <div class="col-md-6">
                        <label class="form-label small fw-semibold" for="dl-modo">Contenido de la hoja</label>
                        <select class="form-select" id="dl-modo" name="modo">
                            <option value="vacia">Plantilla en blanco (para llenar a mano)</option>
                            <option value="con_datos">Pre-llenada con alumnos del sistema</option>
                        </select>
                    </div>

                    <div class="col-md-6">
                        <label class="form-label small fw-semibold" for="dl-anio">Año lectivo</label>
                        <select class="form-select" id="dl-anio" name="anio">
                            <?php foreach ($catalogos['anios'] as $a): ?>
                                <option value="<?= (int) $a['anio'] ?>" <?= (int) $a['anio'] === $anioDefault ? 'selected' : '' ?>>
                                    <?= (int) $a['anio'] ?><?= !empty($a['activo']) ? ' (Activo)' : '' ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </div>

                    <div class="col-md-4">
                        <label class="form-label small fw-semibold" for="dl-nivel">Nivel (opcional)</label>
                        <select class="form-select" id="dl-nivel" name="nivel_id">
                            <option value="">Todos los niveles</option>
                            <?php foreach ($catalogos['niveles'] as $n): ?>
                                <option value="<?= (int) $n['id'] ?>"><?= htmlspecialchars($n['nombre']) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>

                    <div class="col-md-4">
                        <label class="form-label small fw-semibold" for="dl-grado">Grado (opcional)</label>
                        <select class="form-select" id="dl-grado" name="grado_id">
                            <option value="">Todos los grados</option>
                            <?php foreach ($catalogos['grados'] as $g): ?>
                                <option value="<?= (int) $g['id'] ?>" data-nivel-id="<?= (int) $g['nivel_id'] ?>" data-nivel-nombre="<?= htmlspecialchars($g['nivel_nombre']) ?>" data-grado-nombre="<?= htmlspecialchars($g['nombre']) ?>">
                                    <?= htmlspecialchars($g['nivel_nombre'] . ' - ' . $g['nombre']) ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </div>

                    <div class="col-md-4">
                        <label class="form-label small fw-semibold" for="dl-seccion">Sección (opcional)</label>
                        <select class="form-select" id="dl-seccion" name="seccion_id">
                            <option value="">Todas</option>
                            <?php foreach ($catalogos['secciones'] as $s): ?>
                                <option value="<?= (int) $s['id'] ?>"><?= htmlspecialchars($s['nombre']) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>

                    <?php if ($criterio === 'calificaciones'): ?>
                        <div class="col-md-6">
                            <label class="form-label small fw-semibold" for="dl-curso">Curso pre-llenado (opcional)</label>
                            <select class="form-select" id="dl-curso" name="curso_id">
                                <option value="">Seleccionar luego en Excel</option>
                                <?php foreach ($catalogos['cursos'] as $c): ?>
                                    <option value="<?= (int) $c['id'] ?>" data-grado="<?= htmlspecialchars((string) $c['grado']) ?>">
                                        <?= htmlspecialchars($c['grado'] . ' · ' . $c['nombre']) ?>
                                    </option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div class="col-md-6">
                            <label class="form-label small fw-semibold" for="dl-periodo">Periodo pre-llenado (opcional)</label>
                            <select class="form-select" id="dl-periodo" name="periodo_id">
                                <option value="">Seleccionar luego en Excel</option>
                                <?php foreach ($catalogos['periodos'] as $p): ?>
                                    <option value="<?= (int) $p['id'] ?>"><?= htmlspecialchars($p['nombre']) ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                    <?php elseif ($criterio === 'pagos'): ?>
                        <div class="col-md-12">
                            <label class="form-label small fw-semibold" for="dl-concepto">Concepto de pago pre-llenado (opcional)</label>
                            <select class="form-select" id="dl-concepto" name="concepto_id">
                                <option value="">Seleccionar luego en Excel</option>
                                <?php foreach ($catalogos['conceptos'] as $cp): ?>
                                    <option value="<?= (int) $cp['id'] ?>">
                                        <?= htmlspecialchars($cp['descripcion']) ?>
                                        <?= $cp['monto_default'] !== null ? ' (S/ ' . number_format((float) $cp['monto_default'], 2) . ')' : ' (Tarifa variable)' ?>
                                    </option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                    <?php endif; ?>

                    <div class="col-12 pt-2">
                        <button type="submit" class="btn btn-success w-100 fw-semibold d-inline-flex align-items-center justify-content-center gap-2 py-2" style="border-radius: 10px;">
                            <i class="bi bi-download"></i> Descargar Excel de <?= htmlspecialchars($criteriosPermitidos[$criterio]['titulo']) ?>
                        </button>
                    </div>
                </form>
            </section>
        </div>

        <!-- Paso 3: Subir archivo llenado offline y previsualizar -->
        <div class="col-lg-6">
            <section class="excel-card p-4 h-100">
                <h2 class="h5 fw-bold text-dark mb-2 d-flex align-items-center gap-2">
                    <span class="step-badge">3</span> Subir Excel Llenado al Sistema
                </h2>
                <p class="text-muted small mb-3">
                    Primero validaremos cada fila y te mostraremos una vista previa antes de guardar en la base de datos.
                </p>

                <form method="POST" enctype="multipart/form-data" class="row g-3">
                    <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken, ENT_QUOTES) ?>">
                    <input type="hidden" name="action" value="analizar">
                    <input type="hidden" name="criterio" value="<?= htmlspecialchars($criterio) ?>">

                    <div class="col-12">
                        <label class="dropzone-box w-100" for="archivo_excel">
                            <i class="bi bi-cloud-arrow-up-fill fs-1 text-primary mb-2 d-block"></i>
                            <span class="fw-bold text-dark d-block" id="dropzone-title">Selecciona tu archivo Excel (.xlsx) o CSV</span>
                            <span class="text-muted small d-block mt-1">Criterio activo: <strong><?= htmlspecialchars($criteriosPermitidos[$criterio]['titulo']) ?></strong> · Máximo 8 MB</span>
                            <input class="form-control mt-3" type="file" id="archivo_excel" name="archivo_excel" accept=".xlsx,.csv" required>
                        </label>
                    </div>

                    <div class="col-12">
                        <div class="bg-light border rounded p-3 small text-muted">
                            <strong class="text-dark d-block mb-1"><i class="bi bi-columns-gap me-1"></i>Columnas esperadas para <?= htmlspecialchars($criteriosPermitidos[$criterio]['titulo']) ?>:</strong>
                            <code class="text-primary" style="font-size: 0.78rem;"><?= htmlspecialchars(implode(', ', $criteriosPermitidos[$criterio]['headers'])) ?></code>
                        </div>
                    </div>

                    <div class="col-12 pt-1">
                        <button type="submit" class="btn btn-primary w-100 fw-semibold d-inline-flex align-items-center justify-content-center gap-2 py-2" style="border-radius: 10px;">
                            <i class="bi bi-shield-check"></i> Analizar y Previsualizar Registros
                        </button>
                    </div>
                </form>
            </section>
        </div>
    </div>

    <?php if ($preview !== null): ?>
        <?php
        $counts = $preview['analisis']['counts'] ?? ['valido' => 0, 'advertencia' => 0, 'error' => 0];
        $previewRows = $preview['analisis']['rows'] ?? [];
        ?>
        <section class="excel-card p-4 mb-4">
            <div class="d-flex flex-wrap justify-content-between align-items-center gap-3 mb-3">
                <div>
                    <h2 class="h5 fw-bold text-dark mb-1">
                        <i class="bi bi-table text-primary me-1"></i> Vista Previa de Validación: <?= htmlspecialchars($preview['archivo']) ?>
                    </h2>
                    <div class="d-flex flex-wrap gap-2 mt-2">
                        <span class="badge bg-success-subtle text-success border border-success-subtle px-3 py-2">
                            <i class="bi bi-check-circle-fill me-1"></i> <?= (int) $counts['valido'] ?> válidos para importar
                        </span>
                        <span class="badge bg-warning-subtle text-warning-emphasis border border-warning-subtle px-3 py-2">
                            <i class="bi bi-skip-forward-fill me-1"></i> <?= (int) $counts['advertencia'] ?> omitidos / duplicados
                        </span>
                        <span class="badge bg-danger-subtle text-danger border border-danger-subtle px-3 py-2">
                            <i class="bi bi-x-circle-fill me-1"></i> <?= (int) $counts['error'] ?> con error
                        </span>
                    </div>
                </div>
                <?php if ((int) $counts['valido'] > 0): ?>
                    <form method="POST" class="m-0">
                        <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken, ENT_QUOTES) ?>">
                        <input type="hidden" name="action" value="confirmar">
                        <input type="hidden" name="criterio" value="<?= htmlspecialchars($criterio) ?>">
                        <input type="hidden" name="preview_token" value="<?= htmlspecialchars($preview['token'], ENT_QUOTES) ?>">
                        <button type="submit" class="btn btn-success fw-semibold px-4 py-2 d-inline-flex align-items-center gap-2 shadow-sm" style="border-radius: 10px;">
                            <i class="bi bi-check2-all"></i> Confirmar e Importar <?= (int) $counts['valido'] ?> Válidos
                        </button>
                    </form>
                <?php endif; ?>
            </div>

            <div class="table-responsive">
                <table class="table table-hover align-middle mb-0">
                    <thead class="table-dark">
                        <tr>
                            <th style="width: 90px;" class="text-center">Fila Excel</th>
                            <th style="width: 140px;">Estado</th>
                            <th>Resumen del Registro</th>
                            <th>Observación / Validación</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($previewRows as $item): ?>
                            <?php
                            $badge = match ($item['estado']) {
                                'valido' => '<span class="badge bg-success-subtle text-success border border-success-subtle"><i class="bi bi-check-circle-fill me-1"></i>Válido</span>',
                                'advertencia' => '<span class="badge bg-warning-subtle text-warning-emphasis border border-warning-subtle"><i class="bi bi-exclamation-circle-fill me-1"></i>Omitido</span>',
                                default => '<span class="badge bg-danger-subtle text-danger border border-danger-subtle"><i class="bi bi-x-circle-fill me-1"></i>Error</span>',
                            };
                            ?>
                            <tr>
                                <td class="text-center font-monospace fw-bold">#<?= (int) $item['fila'] ?></td>
                                <td><?= $badge ?></td>
                                <td class="fw-semibold text-dark small"><?= htmlspecialchars($item['resumen']) ?></td>
                                <td class="small text-muted"><?= htmlspecialchars($item['mensaje']) ?></td>
                            </tr>
                        <?php endforeach; ?>
                        <?php if (!$previewRows): ?>
                            <tr><td colspan="4" class="text-center text-muted py-4">No se encontraron filas de datos en el archivo.</td></tr>
                        <?php endif; ?>
                    </tbody>
                </table>
            </div>
        </section>
    <?php endif; ?>
</main>
<script src="../assets/js/importar_excel.js" defer></script>
<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/js/bootstrap.bundle.min.js"></script>
</body>
</html>
