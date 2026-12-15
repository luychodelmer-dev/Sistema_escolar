<?php
if (!function_exists('render_floating_dock')) {
    function render_floating_dock(string $activeModule = ''): void
    {
        // Función obsoleta mantenida por retrocompatibilidad.
    }
}

function panel_home_path(): string
{
    $role = $_SESSION['rol'] ?? '';
    return in_array($role, ['director', 'hiperadmin'], true) ? '../director/panel.php' : 'panel.php';
}

function render_app_header(string $homePath, string $logoutPath, string $activeModule = ''): void
{
    $role = $_SESSION['rol'] ?? 'director';
    $roleLabel = match ($role) {
        'hiperadmin' => 'Hiperadministrador',
        'director' => 'Dirección',
        'profesor' => 'Profesor / Docente',
        default => 'Asistente',
    };
    $userName = $_SESSION['nombres'] ?? ($role === 'director' ? 'Director Prueba' : 'Usuario');

    // Determinar la ubicación de la vista actual
    $script = basename($_SERVER['SCRIPT_NAME'] ?? '');
    $isDirectorFolder = strpos($_SERVER['SCRIPT_NAME'] ?? '', '/director/') !== false;

    // Detectar módulo activo si no se especificó
    if ($activeModule === '') {
        if (strpos($script, 'panel') !== false) {
            $activeModule = 'panel';
        } elseif (strpos($script, 'estudiante') !== false) {
            $activeModule = 'estudiantes';
        } elseif (strpos($script, 'nomina') !== false) {
            $activeModule = 'nomina';
        } elseif (strpos($script, 'importar_excel') !== false) {
            $activeModule = 'excel_offline';
        } elseif (strpos($script, 'matricula') !== false) {
            $activeModule = 'matriculas';
        } elseif (strpos($script, 'padre') !== false || strpos($script, 'apoderado') !== false) {
            $activeModule = 'familias';
        } elseif (strpos($script, 'curso') !== false) {
            $activeModule = 'cursos';
        } elseif (strpos($script, 'asistencia') !== false) {
            $activeModule = 'asistencia';
        } elseif (strpos($script, 'reporte_calificacion') !== false) {
            $activeModule = 'reporte_calificaciones';
        } elseif (strpos($script, 'calificacion') !== false) {
            $activeModule = 'calificaciones';
        } elseif (strpos($script, 'cierre') !== false || strpos($script, 'recuperacion') !== false) {
            $activeModule = 'cierre_academico';
        } elseif (strpos($script, 'reporte_pago') !== false) {
            $activeModule = 'reporte_pagos';
        } elseif (strpos($script, 'pago') !== false) {
            $activeModule = 'pagos';
        } elseif (strpos($script, 'permiso') !== false) {
            $activeModule = 'permisos';
        } elseif (strpos($script, 'auditoria') !== false) {
            $activeModule = 'auditoria';
        }
    }

    // Rutas relativas consistentes
    $prefix = $isDirectorFolder ? '../asistente/' : '';
    $dirPrefix = $isDirectorFolder ? '' : '../director/';

    $urlPanel = in_array($role, ['director', 'hiperadmin'], true)
        ? ($isDirectorFolder ? 'panel.php' : '../director/panel.php')
        : ($isDirectorFolder ? '../asistente/panel.php' : 'panel.php');

    $urlEstudiantes    = $prefix . 'estudiantes.php';
    $urlMatriculas     = $prefix . 'matriculas.php';
    $urlExcelOffline   = $prefix . 'importar_excel.php';
    $urlNomina         = $prefix . 'nomina_matriculas.php';
    $urlFamilias       = $prefix . 'padres.php';
    $urlCursos         = $prefix . 'cursos_periodos.php';
    $urlAsistencia     = $prefix . 'asistencia.php';
    $urlCalificaciones = $prefix . 'calificaciones.php';
    $urlReporteCalificaciones = $prefix . 'reporte_calificaciones.php';
    $urlCierreAcademico = $prefix . 'cierre_academico.php';
    $urlPagos          = $prefix . 'pagos.php';
    $urlReportePagos   = $prefix . 'reporte_pagos.php';

    $urlPermisos       = $dirPrefix . 'permisos.php';
    $urlAuditoria      = $dirPrefix . 'auditoria.php';
    $urlVerificar      = $prefix . 'verificar_contacto.php';

    $logoImg = '../assets/images/logo-institucion.jpg.jpg';
    $userImg = '../assets/images/imagen-directora.jpg.png';

    $contactoPendiente = false;
    global $pdo;
    if (isset($pdo) && !empty($_SESSION['user_id'])) {
        static $verifCache = [];
        $uidHeader = (int) $_SESSION['user_id'];
        if (!isset($verifCache[$uidHeader])) {
            try {
                $vStmt = $pdo->prepare('SELECT COALESCE(telefono_verificado, FALSE) AS tv, telefono FROM usuario WHERE id = :id LIMIT 1');
                $vStmt->execute(['id' => $uidHeader]);
                $vRow = $vStmt->fetch();
                if ($vRow) {
                    $tv = ($vRow['tv'] === true || $vRow['tv'] === 't' || $vRow['tv'] === 1 || $vRow['tv'] === '1');
                    $verifCache[$uidHeader] = (!$tv || empty($vRow['telefono']));
                } else {
                    $verifCache[$uidHeader] = false;
                }
            } catch (Throwable) {
                $verifCache[$uidHeader] = false;
            }
        }
        $contactoPendiente = $verifCache[$uidHeader];
    }
    ?>
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.min.css">
    <link href="https://fonts.googleapis.com/css2?family=Plus+Jakarta+Sans:wght@400;500;600;700;800&display=swap" rel="stylesheet">
    <link rel="stylesheet" href="../assets/css/app.css">

    <!-- Barra Lateral de Navegación Persistente -->
    <aside class="app-sidebar" id="appSidebar">
        <!-- Logo y Nombre Institucional -->
        <a class="sidebar-brand-wrapper" href="<?= htmlspecialchars($urlPanel) ?>">
            <img class="sidebar-brand-logo" src="<?= htmlspecialchars($logoImg) ?>" alt="Logo I.E. Divino Maestro">
            <div class="sidebar-brand-text">
                <div class="sidebar-brand-name">I.E. Divino Maestro</div>
                <div class="sidebar-brand-sub">Sistema escolar</div>
            </div>
        </a>

        <!-- Sección GENERAL -->
        <div class="sidebar-nav-group">
            <div class="sidebar-nav-title">GENERAL</div>
            <a href="<?= htmlspecialchars($urlPanel) ?>" class="sidebar-nav-item <?= $activeModule === 'panel' ? 'active' : '' ?>">
                <i class="bi bi-grid<?= $activeModule === 'panel' ? '-fill' : '' ?>"></i>
                <span>Panel</span>
            </a>
        </div>

        <!-- Sección GESTIÓN ACADÉMICA Y ESCOLAR -->
        <div class="sidebar-nav-group">
            <div class="sidebar-nav-title">GESTIÓN ESCOLAR</div>

            <?php if (has_any_permission(['p_estudiantes', 'p_editar'])): ?>
            <a href="<?= htmlspecialchars($urlEstudiantes) ?>" class="sidebar-nav-item <?= $activeModule === 'estudiantes' ? 'active' : '' ?>">
                <i class="bi bi-mortarboard<?= $activeModule === 'estudiantes' ? '-fill' : '' ?>"></i>
                <span>Estudiantes</span>
            </a>
            <?php endif; ?>

            <?php if (has_permission('p_matricular')): ?>
            <a href="<?= htmlspecialchars($urlMatriculas) ?>" class="sidebar-nav-item <?= $activeModule === 'matriculas' ? 'active' : '' ?>">
                <i class="bi bi-journal-bookmark<?= $activeModule === 'matriculas' ? '-fill' : '' ?>"></i>
                <span>Matrículas</span>
            </a>
            <?php endif; ?>

            <?php if (has_any_permission(['p_matricular', 'p_estudiantes', 'p_padres', 'p_calificar', 'p_cobrar'])): ?>
            <a href="<?= htmlspecialchars($urlExcelOffline) ?>" class="sidebar-nav-item <?= $activeModule === 'excel_offline' ? 'active' : '' ?>">
                <i class="bi bi-file-earmark-excel<?= $activeModule === 'excel_offline' ? '-fill' : '' ?>"></i>
                <span>Excel Offline</span>
            </a>
            <?php endif; ?>

            <?php if (has_any_permission(['p_estudiantes', 'p_matricular'])): ?>
            <a href="<?= htmlspecialchars($urlNomina) ?>" class="sidebar-nav-item <?= $activeModule === 'nomina' ? 'active' : '' ?>">
                <i class="bi bi-file-earmark-ruled<?= $activeModule === 'nomina' ? '-fill' : '' ?>"></i>
                <span>Nómina y Reportes</span>
            </a>
            <?php endif; ?>

            <?php if (has_permission('p_padres')): ?>
            <a href="<?= htmlspecialchars($urlFamilias) ?>" class="sidebar-nav-item <?= $activeModule === 'familias' ? 'active' : '' ?>">
                <i class="bi bi-people<?= $activeModule === 'familias' ? '-fill' : '' ?>"></i>
                <span>Padres y Familias</span>
            </a>
            <?php endif; ?>

            <?php if (has_permission('p_cursos_periodos')): ?>
            <a href="<?= htmlspecialchars($urlCursos) ?>" class="sidebar-nav-item <?= $activeModule === 'cursos' ? 'active' : '' ?>">
                <i class="bi bi-book<?= $activeModule === 'cursos' ? '-half' : '' ?>"></i>
                <span>Cursos y Periodos</span>
            </a>
            <?php endif; ?>

            <?php if (has_permission('p_asistencias')): ?>
            <a href="<?= htmlspecialchars($urlAsistencia) ?>" class="sidebar-nav-item <?= $activeModule === 'asistencia' ? 'active' : '' ?>">
                <i class="bi bi-calendar2-check<?= $activeModule === 'asistencia' ? '-fill' : '' ?>"></i>
                <span>Asistencias</span>
            </a>
            <?php endif; ?>

            <?php if (has_permission('p_calificar')): ?>
            <a href="<?= htmlspecialchars($urlCalificaciones) ?>" class="sidebar-nav-item <?= $activeModule === 'calificaciones' ? 'active' : '' ?>">
                <i class="bi bi-pencil-square"></i>
                <span>Calificaciones y Notas</span>
            </a>

            <a href="<?= htmlspecialchars($urlReporteCalificaciones) ?>" class="sidebar-nav-item <?= $activeModule === 'reporte_calificaciones' ? 'active' : '' ?>">
                <i class="bi bi-graph-up-arrow"></i>
                <span>Gráficas de Calificaciones</span>
            </a>
            <?php endif; ?>

            <?php if (has_permission('p_cierre_academico')): ?>
            <a href="<?= htmlspecialchars($urlCierreAcademico) ?>" class="sidebar-nav-item <?= $activeModule === 'cierre_academico' ? 'active' : '' ?>">
                <i class="bi bi-award<?= $activeModule === 'cierre_academico' ? '-fill' : '' ?>"></i>
                <span>Cierre y Vacacional</span>
            </a>
            <?php endif; ?>
        </div>

        <!-- Sección FINANZAS Y CAJA -->
        <?php if (has_any_permission(['p_cobrar', 'p_reportes_caja'])): ?>
        <div class="sidebar-nav-group">
            <div class="sidebar-nav-title">FINANZAS Y CAJA</div>

            <?php if (has_permission('p_cobrar')): ?>
            <a href="<?= htmlspecialchars($urlPagos) ?>" class="sidebar-nav-item <?= $activeModule === 'pagos' ? 'active' : '' ?>">
                <i class="bi bi-credit-card-2-back<?= $activeModule === 'pagos' ? '-fill' : '' ?>"></i>
                <span>Control de Pagos</span>
            </a>
            <?php endif; ?>

            <?php if (has_permission('p_reportes_caja')): ?>
            <a href="<?= htmlspecialchars($urlReportePagos) ?>" class="sidebar-nav-item <?= $activeModule === 'reporte_pagos' ? 'active' : '' ?>">
                <i class="bi bi-cash-stack<?= $activeModule === 'reporte_pagos' ? '-fill' : '' ?>"></i>
                <span>Reporte de Caja</span>
            </a>
            <?php endif; ?>
        </div>
        <?php endif; ?>

        <!-- Sección DIRECCIÓN (Solo Director / Hiperadmin) -->
        <?php if (in_array($role, ['director', 'hiperadmin'], true)): ?>
        <div class="sidebar-nav-group">
            <div class="sidebar-nav-title">DIRECCIÓN</div>

            <a href="<?= htmlspecialchars($urlPermisos) ?>" class="sidebar-nav-item <?= $activeModule === 'permisos' ? 'active' : '' ?>">
                <i class="bi bi-shield-lock<?= $activeModule === 'permisos' ? '-fill' : '' ?>"></i>
                <span>Permisos Asistentes</span>
            </a>

            <a href="<?= htmlspecialchars($urlAuditoria) ?>" class="sidebar-nav-item <?= $activeModule === 'auditoria' ? 'active' : '' ?>">
                <i class="bi bi-clock-history"></i>
                <span>Auditoría de Sistema</span>
            </a>
        </div>
        <?php endif; ?>
    </aside>

    <!-- Fondo de overlay para móvil -->
    <div class="sidebar-backdrop" id="sidebarBackdrop"></div>

    <!-- Barra Superior (Topbar) con perfil de usuario -->
    <header class="app-topbar">
        <!-- Botón toggle de menú móvil -->
        <button type="button" class="btn btn-sm btn-light border d-lg-none sidebar-mobile-toggle" id="sidebarMobileBtn" aria-label="Abrir menú">
            <i class="bi bi-list fs-5"></i>
        </button>

        <!-- Menú de Usuario a la derecha -->
        <div class="user-menu-wrapper ms-auto">
            <button type="button" class="user-menu-btn" id="userMenuBtn" aria-expanded="false" aria-label="Menú de usuario">
                <img class="user-menu-avatar" src="<?= htmlspecialchars($userImg) ?>" alt="<?= htmlspecialchars($userName) ?>">
                <div class="user-menu-meta d-none d-sm-block">
                    <div class="user-menu-name"><?= htmlspecialchars($userName) ?></div>
                    <div class="user-menu-role"><?= htmlspecialchars($roleLabel) ?></div>
                </div>
                <i class="bi bi-chevron-down user-menu-chevron ms-1"></i>
            </button>

            <!-- Menú desplegable -->
            <div class="user-dropdown-menu" id="userDropdownMenu">
                <div class="user-dropdown-header">
                    <div class="fw-bold text-dark text-truncate" style="font-size: 0.9rem;"><?= htmlspecialchars($userName) ?></div>
                    <div class="text-muted text-truncate" style="font-size: 0.78rem;"><?= htmlspecialchars($roleLabel) ?></div>
                </div>
                <a href="<?= htmlspecialchars($urlPanel) ?>" class="user-dropdown-item">
                    <i class="bi bi-house-door text-muted"></i>
                    <span>Panel Principal</span>
                </a>
                <a href="<?= htmlspecialchars($urlVerificar) ?>" class="user-dropdown-item d-flex align-items-center justify-content-between">
                    <span><i class="bi bi-shield-check text-primary me-1"></i> Verificar Correo y Celular</span>
                    <?php if ($contactoPendiente): ?>
                        <span class="badge bg-warning-subtle text-warning-emphasis border border-warning-subtle" style="font-size: 0.68rem;">Pendiente</span>
                    <?php else: ?>
                        <span class="badge bg-success-subtle text-success border border-success-subtle" style="font-size: 0.68rem;">OK</span>
                    <?php endif; ?>
                </a>
                <?php if (in_array($role, ['director', 'hiperadmin'], true)): ?>
                <a href="<?= htmlspecialchars($urlAuditoria) ?>" class="user-dropdown-item">
                    <i class="bi bi-clock-history text-muted"></i>
                    <span>Auditoría</span>
                </a>
                <?php endif; ?>
                <div class="border-top my-1"></div>
                <a href="<?= htmlspecialchars($logoutPath) ?>" class="user-dropdown-item text-danger">
                    <i class="bi bi-box-arrow-right"></i>
                    <span>Cerrar sesión</span>
                </a>
            </div>
        </div>
    </header>

    <script src="../assets/js/header.js" defer></script>
    <script src="../assets/js/app_filtros.js" defer></script>
    <?php
}
