<?php
require_once __DIR__ . '/../../app/bootstrap.php';
require_once __DIR__ . '/../../app/auth.php';
require_once __DIR__ . '/../../app/header.php';
require_once __DIR__ . '/../../app/services/mail_service.php';
require_once __DIR__ . '/../../app/services/verification_service.php';
require_once __DIR__ . '/../../app/services/google_oauth_service.php';
require_once __DIR__ . '/../../app/services/persona_service.php';

require_director();
asegurar_esquema_google_usuario($pdo);
asegurar_esquema_personas_y_docentes($pdo);

// Esquema de permisos ya definido en database/schema_mysql.sql

$moduloPorCodigo = [
    'p_estudiantes' => ['modulo' => 'estudiantes', 'icono' => 'bi-person-badge', 'orden' => 1],
    'p_padres' => ['modulo' => 'estudiantes', 'icono' => 'bi-people', 'orden' => 2],
    'p_editar' => ['modulo' => 'estudiantes', 'icono' => 'bi-person-gear', 'orden' => 3],
    'p_matricular' => ['modulo' => 'matriculas', 'icono' => 'bi-journal-check', 'orden' => 4],
    'p_cursos_periodos' => ['modulo' => 'matriculas', 'icono' => 'bi-calendar3-range', 'orden' => 5],
    'p_calificar' => ['modulo' => 'calificaciones', 'icono' => 'bi-card-checklist', 'orden' => 6],
    'p_asistencias' => ['modulo' => 'calificaciones', 'icono' => 'bi-calendar2-check', 'orden' => 7],
    'p_cierre_academico' => ['modulo' => 'calificaciones', 'icono' => 'bi-award', 'orden' => 8],
    'p_cobrar' => ['modulo' => 'pagos', 'icono' => 'bi-cash-coin', 'orden' => 9],
    'p_reportes_caja' => ['modulo' => 'pagos', 'icono' => 'bi-file-earmark-spreadsheet', 'orden' => 10],
    'p_auditoria' => ['modulo' => 'auditoria', 'icono' => 'bi-shield-shaded', 'orden' => 11],
];

try {
    $permisos = $pdo->query('
        SELECT id, codigo, nombre, descripcion, COALESCE(modulo, \'general\') AS modulo, COALESCE(icono, \'bi-shield-check\') AS icono, COALESCE(orden, 10) AS orden 
        FROM permisos 
        WHERE activo = TRUE 
        ORDER BY orden ASC, nombre ASC
    ')->fetchAll();
} catch (Throwable $e) {
    $permisos = $pdo->query('
        SELECT id, codigo, nombre, descripcion 
        FROM permisos 
        WHERE activo = TRUE 
        ORDER BY nombre ASC
    ')->fetchAll();
    foreach ($permisos as &$p) {
        $meta = $moduloPorCodigo[$p['codigo']] ?? ['modulo' => 'general', 'icono' => 'bi-shield-check', 'orden' => 10];
        $p['modulo'] = $meta['modulo'];
        $p['icono'] = $meta['icono'];
        $p['orden'] = $meta['orden'];
    }
    unset($p);
    usort($permisos, static fn ($a, $b) => ($a['orden'] <=> $b['orden']) ?: strcasecmp($a['nombre'], $b['nombre']));
}

$modulosDef = [
    'estudiantes' => [
        'titulo' => 'Estudiantes y Familias',
        'icono' => 'bi-people-fill',
        'badge' => 'primary',
        'desc' => 'Gestión de expedientes de alumnos, padres y apoderados',
    ],
    'matriculas' => [
        'titulo' => 'Matrículas y Plan Académico',
        'icono' => 'bi-journal-check',
        'badge' => 'success',
        'desc' => 'Inscripciones por año lectivo, aulas y asignaturas',
    ],
    'calificaciones' => [
        'titulo' => 'Evaluaciones y Calificaciones',
        'icono' => 'bi-card-checklist',
        'badge' => 'warning',
        'desc' => 'Registro de notas oficiales (AD, A, B, C) y cierre',
    ],
    'pagos' => [
        'titulo' => 'Caja y Finanzas',
        'icono' => 'bi-cash-coin',
        'badge' => 'info',
        'desc' => 'Cobros de pensiones, cuota APAFA y reportes de caja',
    ],
    'auditoria' => [
        'titulo' => 'Seguridad y Auditoría',
        'icono' => 'bi-shield-lock-fill',
        'badge' => 'secondary',
        'desc' => 'Supervisión de bitácora y movimientos de usuarios',
    ],
];

$permisosAgrupados = [];
foreach ($permisos as $p) {
    $mod = $p['modulo'] ?? 'general';
    $permisosAgrupados[$mod][] = $p;
}
$tokenCsrf = $_SESSION['csrf_token'] ??= bin2hex(random_bytes(32));
$mensaje = $_SESSION['flash_message'] ?? '';
unset($_SESSION['flash_message']);
$error = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!hash_equals($tokenCsrf, $_POST['csrf_token'] ?? '')) {
        http_response_code(400);
        exit('Solicitud inválida. Recarga la página e inténtalo nuevamente.');
    }

    $action = $_POST['action'] ?? '';
    $usuarioId = filter_var($_POST['usuario_id'] ?? null, FILTER_VALIDATE_INT);
    $seleccionados = $_POST['permisos'] ?? [];
    $seleccionados = is_array($seleccionados) ? array_values(array_unique(array_filter(array_map('intval', $seleccionados), static fn ($id) => $id > 0))) : [];

    try {
        if (in_array($action, ['create', 'update'], true)) {
            $idsActivos = array_column($permisos, 'id');
            if (array_diff($seleccionados, $idsActivos)) {
                throw new RuntimeException('Selecciona permisos válidos.');
            }

            $syncPermisos = static function (int $id, ?array $listaIds = null) use ($pdo, $seleccionados): void {
                $idsAplicar = $listaIds ?? $seleccionados;
                $delete = $pdo->prepare('DELETE FROM usuario_permisos WHERE usuario_id = :usuario_id');
                $delete->execute(['usuario_id' => $id]);
                $insert = $pdo->prepare(
                    'INSERT INTO usuario_permisos (usuario_id, permiso_id, otorgado_por)
                     VALUES (:usuario_id, :permiso_id, :otorgado_por)'
                );
                foreach ($idsAplicar as $permisoId) {
                    $insert->execute([
                        'usuario_id' => $id,
                        'permiso_id' => $permisoId,
                        'otorgado_por' => $_SESSION['user_id'],
                    ]);
                }
            };

            $permisosDocenteIds = array_values(array_map(
                static fn (array $p): int => (int) $p['id'],
                array_filter($permisos, static fn (array $p): bool => in_array($p['codigo'], ['p_calificar', 'p_asistencias'], true))
            ));

            $pdo->beginTransaction();
            if ($action === 'create') {
                $nombres = trim($_POST['nombres'] ?? '');
                $sexoRaw = trim((string) ($_POST['sexo'] ?? ''));
                $sexoNuevo = normalizar_sexo($sexoRaw);
                $correo = trim($_POST['correo'] ?? '');
                $telefono = normalize_phone_number((string) ($_POST['telefono'] ?? ''));
                $password = $_POST['password'] ?? '';
                $rolNuevo = (string) ($_POST['rol'] ?? 'asistente');
                if (!in_array($rolNuevo, ['asistente', 'profesor', 'director', 'hiperadmin'], true)) {
                    throw new RuntimeException('Tipo de cuenta inválido.');
                }
                if (!es_sexo_valido_o_vacio($sexoRaw)) {
                    throw new RuntimeException('Selecciona un sexo válido (Masculino o Femenino).');
                }
                if ($nombres === '' || mb_strlen($nombres) > 150 || strlen($password) < 8) {
                    throw new RuntimeException('Completa un nombre válido y contraseña de al menos 8 caracteres.');
                }
                if (!is_routable_email($correo)) {
                    throw new RuntimeException('Ingresa un correo electrónico con formato válido (puede ser institucional o interno creado por administración).');
                }
                if (!is_valid_phone_number($telefono)) {
                    throw new RuntimeException('Ingresa un número de teléfono celular válido vinculado (9 dígitos, ej. 987654321).');
                }
                $stmt = $pdo->prepare('SELECT 1 FROM usuario WHERE LOWER(TRIM(correo)) = LOWER(:correo)');
                $stmt->execute(['correo' => $correo]);
                if ($stmt->fetchColumn()) {
                    throw new RuntimeException('Ya existe una cuenta con ese correo.');
                }
                $telStmt = $pdo->prepare('SELECT 1 FROM usuario WHERE telefono = :telefono');
                $telStmt->execute(['telefono' => $telefono]);
                if ($telStmt->fetchColumn()) {
                    throw new RuntimeException('Ese número de teléfono ya está vinculado a otra cuenta.');
                }
                $stmt = $pdo->prepare(
                    "INSERT INTO usuario (nombres, sexo, correo, telefono, correo_verificado, correo_verificado_en, password_hash, rol)
                     VALUES (:nombres, :sexo, :correo, :telefono, TRUE, CURRENT_TIMESTAMP, :password_hash, :rol)"
                );
                $stmt->execute([
                    'nombres' => $nombres,
                    'sexo' => $sexoNuevo,
                    'correo' => $correo,
                    'telefono' => $telefono,
                    'password_hash' => password_hash($password, PASSWORD_DEFAULT),
                    'rol' => $rolNuevo,
                ]);
                $usuarioId = (int) $pdo->lastInsertId();
                if ($rolNuevo === 'asistente') {
                    $syncPermisos($usuarioId);
                } elseif ($rolNuevo === 'profesor') {
                    $syncPermisos($usuarioId, $permisosDocenteIds);
                }
                $pdo->commit();
                $rolLabelAudit = match ($rolNuevo) {
                    'hiperadmin' => 'Superusuario',
                    'director' => 'Director',
                    'profesor' => 'Profesor',
                    default => 'Asistente',
                };
                $accionAudit = match ($rolNuevo) {
                    'asistente' => 'asistente_creado',
                    'profesor' => 'profesor_creado',
                    default => 'superusuario_creado',
                };
                registrar_auditoria($accionAudit, "{$rolLabelAudit} creado: {$nombres} ({$correo}, Tel: {$telefono}).");
                $mensaje = "{$rolLabelAudit} creado correctamente con correo asignado por administración.";
            } else {
                if (!$usuarioId) {
                    throw new RuntimeException('Usuario inválido.');
                }
                $stmt = $pdo->prepare("SELECT nombres, correo, rol FROM usuario WHERE id = :id AND rol IN ('asistente', 'profesor')");
                $stmt->execute(['id' => $usuarioId]);
                $asistente = $stmt->fetch();
                if (!$asistente) {
                    throw new RuntimeException('Usuario inválido.');
                }
                if ($asistente['rol'] === 'profesor') {
                    // Los profesores únicamente pueden contar con permisos de notas y asistencias
                    $soloDocentes = array_values(array_intersect($seleccionados, $permisosDocenteIds));
                    $syncPermisos($usuarioId, $soloDocentes ?: $permisosDocenteIds);
                } else {
                    $syncPermisos($usuarioId);
                }
                $pdo->commit();
                registrar_auditoria('cambio_permisos', "Permisos actualizados para {$asistente['nombres']} ({$asistente['correo']}).");
                $mensaje = 'Permisos actualizados correctamente.';
            }
        } elseif (in_array($action, ['revoke', 'restore'], true) && $usuarioId) {
            if ($action === 'revoke' && $usuarioId === (int) ($_SESSION['user_id'] ?? 0)) {
                throw new RuntimeException('No puedes revocar tu propia cuenta activa.');
            }
            $uTargetStmt = $pdo->prepare("SELECT id, nombres, rol FROM usuario WHERE id = :id AND rol IN ('asistente', 'profesor', 'director', 'hiperadmin')");
            $uTargetStmt->execute(['id' => $usuarioId]);
            $uTarget = $uTargetStmt->fetch();
            if (!$uTarget) {
                throw new RuntimeException('Usuario inválido.');
            }
            if ($action === 'revoke' && in_array($uTarget['rol'], ['director', 'hiperadmin'], true)) {
                $activosStmt = $pdo->prepare("SELECT COUNT(*) FROM usuario WHERE rol IN ('director', 'hiperadmin') AND estado = TRUE AND id <> :id");
                $activosStmt->execute(['id' => $usuarioId]);
                if ((int) $activosStmt->fetchColumn() < 1) {
                    throw new RuntimeException('Debe existir al menos un Director o Superusuario activo en el sistema.');
                }
            }
            $stmt = $pdo->prepare("UPDATE usuario SET estado = :estado, actualizado_en = CURRENT_TIMESTAMP WHERE id = :id");
            $estado = $action === 'restore';
            $stmt->bindValue(':estado', $estado, PDO::PARAM_BOOL);
            $stmt->bindValue(':id', $usuarioId, PDO::PARAM_INT);
            $stmt->execute();
            registrar_auditoria($action === 'revoke' ? 'acceso_revocado' : 'acceso_restaurado', "Acceso {$action} para {$uTarget['nombres']} (rol: {$uTarget['rol']}, ID: {$usuarioId}).", $usuarioId);
            $mensaje = $action === 'revoke' ? 'Acceso revocado.' : 'Acceso restaurado.';
        } elseif ($action === 'reset_password' && $usuarioId) {
            $newPassword = $_POST['new_password'] ?? '';
            $confirmPassword = $_POST['confirm_password'] ?? '';
            if (strlen($newPassword) < 8) {
                throw new RuntimeException('La nueva contraseña debe tener al menos 8 caracteres.');
            }
            if ($newPassword !== $confirmPassword) {
                throw new RuntimeException('Las contraseñas no coinciden.');
            }
            $stmt = $pdo->prepare("SELECT nombres, correo, rol FROM usuario WHERE id = :id AND rol IN ('asistente', 'profesor', 'director', 'hiperadmin')");
            $stmt->execute(['id' => $usuarioId]);
            $usuarioTarget = $stmt->fetch();
            if (!$usuarioTarget) {
                throw new RuntimeException('Usuario inválido.');
            }
            $hash = password_hash($newPassword, PASSWORD_DEFAULT);
            $update = $pdo->prepare("UPDATE usuario SET password_hash = :hash, actualizado_en = CURRENT_TIMESTAMP WHERE id = :id");
            $update->execute(['hash' => $hash, 'id' => $usuarioId]);

            // Invalida solicitudes pendientes de este usuario
            $cancelStmt = $pdo->prepare("UPDATE solicitud_reseteo_password SET estado = 'completada', completado_en = CURRENT_TIMESTAMP WHERE usuario_id = :id AND estado = 'pendiente'");
            $cancelStmt->execute(['id' => $usuarioId]);

            registrar_auditoria('password_restablecida_director', "El director restableció la contraseña para {$usuarioTarget['nombres']} ({$usuarioTarget['correo']}).", $usuarioId);
            $mensaje = "Contraseña restablecida correctamente para {$usuarioTarget['nombres']}.";
        } elseif ($action === 'update_contact' && $usuarioId) {
            $correo = trim((string) ($_POST['correo'] ?? ''));
            $telefono = normalize_phone_number((string) ($_POST['telefono'] ?? ''));
            $sexoRaw = trim((string) ($_POST['sexo'] ?? ''));
            if (!es_sexo_valido_o_vacio($sexoRaw)) {
                throw new RuntimeException('Selecciona un sexo válido (Masculino o Femenino).');
            }
            $sexoAct = normalizar_sexo($sexoRaw);
            if (!is_routable_email($correo)) {
                throw new RuntimeException('Ingresa un correo electrónico con formato válido.');
            }
            if (!is_valid_phone_number($telefono)) {
                throw new RuntimeException('Ingresa un número de teléfono celular válido (9 dígitos, ej. 987654321).');
            }

            $esPropiaCuenta = ($usuarioId === (int) ($_SESSION['user_id'] ?? 0));
            $targetStmt = $pdo->prepare("SELECT id, nombres, sexo, correo, telefono, rol FROM usuario WHERE id = :id");
            $targetStmt->execute(['id' => $usuarioId]);
            $targetUser = $targetStmt->fetch();
            if (!$targetUser || (!$esPropiaCuenta && !in_array($targetUser['rol'], ['asistente', 'profesor', 'director', 'hiperadmin'], true))) {
                throw new RuntimeException('No tienes permiso para modificar los datos de esta cuenta.');
            }

            $dupMail = $pdo->prepare('SELECT 1 FROM usuario WHERE LOWER(TRIM(correo)) = LOWER(:correo) AND id <> :id');
            $dupMail->execute(['correo' => $correo, 'id' => $usuarioId]);
            if ($dupMail->fetchColumn()) {
                throw new RuntimeException('Ese correo ya está asignado a otro usuario.');
            }

            $dupTel = $pdo->prepare('SELECT 1 FROM usuario WHERE telefono = :telefono AND id <> :id');
            $dupTel->execute(['telefono' => $telefono, 'id' => $usuarioId]);
            if ($dupTel->fetchColumn()) {
                throw new RuntimeException('Ese número de teléfono ya está vinculado a otro usuario.');
            }

            $cambioCorreo = strtolower(trim((string) ($targetUser['correo'] ?? ''))) !== strtolower($correo);
            $cambioTel = normalize_phone_number((string) ($targetUser['telefono'] ?? '')) !== $telefono;

            $upd = $pdo->prepare(
                'UPDATE usuario
                 SET sexo = :sexo,
                     correo = :correo,
                     telefono = :telefono,
                     correo_verificado = CASE WHEN :cambio_correo THEN TRUE ELSE correo_verificado END,
                     correo_verificado_en = CASE WHEN :cambio_correo THEN CURRENT_TIMESTAMP ELSE correo_verificado_en END,
                     google_sub = CASE WHEN :cambio_correo THEN NULL ELSE google_sub END,
                     google_email = CASE WHEN :cambio_correo THEN NULL ELSE google_email END,
                     google_vinculado_en = CASE WHEN :cambio_correo THEN NULL ELSE google_vinculado_en END,
                     telefono_verificado = CASE WHEN :cambio_tel THEN FALSE ELSE telefono_verificado END,
                     telefono_verificado_en = CASE WHEN :cambio_tel THEN NULL ELSE telefono_verificado_en END,
                     actualizado_en = CURRENT_TIMESTAMP
                 WHERE id = :id'
            );
            $upd->bindValue(':sexo', $sexoAct, $sexoAct === null ? PDO::PARAM_NULL : PDO::PARAM_STR);
            $upd->bindValue(':correo', $correo);
            $upd->bindValue(':telefono', $telefono);
            $upd->bindValue(':cambio_correo', $cambioCorreo, PDO::PARAM_BOOL);
            $upd->bindValue(':cambio_tel', $cambioTel, PDO::PARAM_BOOL);
            $upd->bindValue(':id', $usuarioId, PDO::PARAM_INT);
            $upd->execute();

            if ($cambioCorreo) {
                $pdo->prepare("UPDATE verificacion_contacto SET estado = 'cancelado' WHERE usuario_id = :id AND tipo = 'correo' AND estado = 'pendiente'")
                    ->execute(['id' => $usuarioId]);
            }
            if ($cambioTel) {
                $pdo->prepare("UPDATE verificacion_contacto SET estado = 'cancelado' WHERE usuario_id = :id AND tipo = 'telefono' AND estado = 'pendiente'")
                    ->execute(['id' => $usuarioId]);
            }

            registrar_auditoria('actualizar_contacto_usuario', "Actualizó correo ({$correo}) y teléfono ({$telefono}) de {$targetUser['nombres']}.", $usuarioId);
            $mensaje = "Correo y teléfono actualizados para {$targetUser['nombres']}.";
        } elseif ($action === 'aprobar_verif_telefono') {
            $verifId = filter_var($_POST['verificacion_id'] ?? 0, FILTER_VALIDATE_INT);
            if ($verifId) {
                $vStmt = $pdo->prepare("SELECT usuario_id, destino FROM verificacion_contacto WHERE id = :id AND tipo = 'telefono' AND estado = 'pendiente' LIMIT 1");
                $vStmt->execute(['id' => $verifId]);
                $vRow = $vStmt->fetch();
                if ($vRow) {
                    $pdo->beginTransaction();
                    $pdo->prepare('UPDATE usuario SET telefono_verificado = TRUE, telefono_verificado_en = CURRENT_TIMESTAMP, actualizado_en = CURRENT_TIMESTAMP WHERE id = :uid')
                        ->execute(['uid' => $vRow['usuario_id']]);
                    $pdo->prepare("UPDATE verificacion_contacto SET estado = 'verificado', verificado_en = CURRENT_TIMESTAMP WHERE id = :id")
                        ->execute(['id' => $verifId]);
                    $pdo->commit();
                    registrar_auditoria('verificacion_telefono_aprobada_director', "Dirección validó el teléfono {$vRow['destino']} (usuario ID {$vRow['usuario_id']}).", (int) $vRow['usuario_id']);
                    $mensaje = 'Verificación telefónica confirmada correctamente.';
                }
            }
        } elseif ($action === 'reject_request') {
            $reqId = filter_var($_POST['solicitud_id'] ?? 0, FILTER_VALIDATE_INT);
            if ($reqId) {
                $cancelReq = $pdo->prepare("UPDATE solicitud_reseteo_password SET estado = 'rechazada' WHERE id = :id AND estado = 'pendiente'");
                $cancelReq->execute(['id' => $reqId]);
                registrar_auditoria('solicitud_reseteo_rechazada', "El director rechazó la solicitud de reseteo #{$reqId}.");
                $mensaje = 'Solicitud de recuperación rechazada.';
            }
        } else {
            throw new RuntimeException('Acción inválida.');
        }
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        $error = $e->getMessage();
    }
}

$usuarioActualStmt = $pdo->prepare('SELECT id, nombres, sexo, correo, telefono, rol, COALESCE(correo_verificado, FALSE) AS correo_verificado, COALESCE(telefono_verificado, FALSE) AS telefono_verificado, google_sub, google_email FROM usuario WHERE id = :id LIMIT 1');
$usuarioActualStmt->execute(['id' => (int) ($_SESSION['user_id'] ?? 0)]);
$usuarioActual = $usuarioActualStmt->fetch();
$directivos = $pdo->query("SELECT id, nombres, sexo, correo, telefono, rol, estado, COALESCE(correo_verificado, FALSE) AS correo_verificado, COALESCE(telefono_verificado, FALSE) AS telefono_verificado, google_sub, google_email FROM usuario WHERE rol IN ('director', 'hiperadmin') ORDER BY (rol = 'hiperadmin') DESC, nombres")->fetchAll();
$profesores = $pdo->query("SELECT id, nombres, sexo, correo, telefono, estado, COALESCE(correo_verificado, FALSE) AS correo_verificado, COALESCE(telefono_verificado, FALSE) AS telefono_verificado, google_sub, google_email FROM usuario WHERE rol = 'profesor' ORDER BY nombres")->fetchAll();
$asistentes = $pdo->query("SELECT id, nombres, sexo, correo, telefono, estado, COALESCE(correo_verificado, FALSE) AS correo_verificado, COALESCE(telefono_verificado, FALSE) AS telefono_verificado, google_sub, google_email FROM usuario WHERE rol = 'asistente' ORDER BY nombres")->fetchAll();
$cursosPorProfesor = [];
foreach ($pdo->query('SELECT profesor_id, nombre, grado FROM curso WHERE activo = TRUE AND profesor_id IS NOT NULL ORDER BY grado, nombre')->fetchAll() as $cProf) {
    $cursosPorProfesor[(int) $cProf['profesor_id']][] = $cProf;
}
try {
    $asignaciones = $pdo->query(
        'SELECT asignacion.usuario_id, permiso.id AS permiso_id, permiso.codigo, permiso.nombre, COALESCE(permiso.modulo, \'general\') AS modulo
         FROM usuario_permisos AS asignacion
         JOIN permisos AS permiso ON permiso.id = asignacion.permiso_id
         ORDER BY COALESCE(permiso.orden, 10) ASC, permiso.nombre ASC'
    )->fetchAll();
} catch (Throwable $e) {
    $asignaciones = $pdo->query(
        'SELECT asignacion.usuario_id, permiso.id AS permiso_id, permiso.codigo, permiso.nombre
         FROM usuario_permisos AS asignacion
         JOIN permisos AS permiso ON permiso.id = asignacion.permiso_id
         ORDER BY permiso.nombre ASC'
    )->fetchAll();
    foreach ($asignaciones as &$asig) {
        $asig['modulo'] = $moduloPorCodigo[$asig['codigo']]['modulo'] ?? 'general';
    }
    unset($asig);
}
$mapa = [];
foreach ($asignaciones as $asignacion) {
    $mapa[$asignacion['usuario_id']][(int) $asignacion['permiso_id']] = [
        'nombre' => $asignacion['nombre'],
        'codigo' => $asignacion['codigo'],
        'modulo' => $asignacion['modulo'],
    ];
}

$ahoraTs = time();
$ahoraSql = date('Y-m-d H:i:s', $ahoraTs);
$solicitudesPendientes = [];
try {
    $solStmt = $pdo->prepare(
        "SELECT s.id, s.usuario_id, s.codigo, s.ip_solicitud, s.creado_en, s.expira_en,
                u.nombres, u.correo, u.telefono, u.rol
         FROM solicitud_reseteo_password s
         JOIN usuario u ON u.id = s.usuario_id
         WHERE s.estado = 'pendiente'
           AND s.expira_en > :ahora
           AND COALESCE(s.canal, 'direccion') = 'direccion'
           AND u.rol IN ('asistente', 'profesor', 'director', 'hiperadmin')
         ORDER BY s.creado_en DESC"
    );
    $solStmt->execute(['ahora' => $ahoraSql]);
    $solicitudesPendientes = $solStmt->fetchAll();
    foreach ($solicitudesPendientes as &$solItem) {
        $expTs = strtotime((string) ($solItem['expira_en'] ?? '')) ?: $ahoraTs;
        $solItem['min_restantes'] = max(0, (int) floor(($expTs - $ahoraTs) / 60));
    }
    unset($solItem);
} catch (Throwable $e) {
    $solicitudesPendientes = [];
}

$verifTelefonosPendientes = [];
try {
    $vtStmt = $pdo->prepare(
        "SELECT v.id, v.usuario_id, v.destino, v.codigo, v.creado_en, v.expira_en,
                u.nombres, u.correo
         FROM verificacion_contacto v
         JOIN usuario u ON u.id = v.usuario_id
         WHERE v.tipo = 'telefono'
           AND v.estado = 'pendiente'
           AND v.expira_en > :ahora
         ORDER BY v.creado_en DESC"
    );
    $vtStmt->execute(['ahora' => $ahoraSql]);
    $verifTelefonosPendientes = $vtStmt->fetchAll();
    foreach ($verifTelefonosPendientes as &$vtItem) {
        $expTs = strtotime((string) ($vtItem['expira_en'] ?? '')) ?: $ahoraTs;
        $vtItem['min_restantes'] = max(0, (int) floor(($expTs - $ahoraTs) / 60));
    }
    unset($vtItem);
} catch (Throwable) {
    $verifTelefonosPendientes = [];
}
?>
<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Permisos - Sistema Escolar</title>
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Plus+Jakarta+Sans:wght@400;500;600;700;800&display=swap" rel="stylesheet">
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet">
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.min.css">
    <link rel="stylesheet" href="../assets/css/app.css">
    <link rel="stylesheet" href="../assets/css/permisos.css">
</head>
<body>
<?php render_app_header(panel_home_path(), '../asistente/logout.php'); ?>
<main class="container py-4">
    <div class="d-flex flex-wrap justify-content-between align-items-center gap-3 mb-4">
        <div>
            <h1 class="h3 fw-bold mb-1 text-dark d-flex align-items-center gap-2">
                <i class="bi bi-shield-lock-fill text-primary"></i> Gestionar Usuarios y Permisos
            </h1>
            <p class="text-muted mb-0 small">Crea superusuarios (Director / Hiperadministrador) y asistentes con permisos granulares.</p>
        </div>
        <a href="<?= htmlspecialchars(panel_home_path()) ?>" class="btn btn-outline-primary d-inline-flex align-items-center gap-1 px-3 py-2 fw-semibold" style="border-radius: 10px; font-size: 0.96rem;">
            <i class="bi bi-arrow-left"></i> Volver al Panel
        </a>
    </div>
    <?php if ($mensaje !== ''): ?>
        <div class="alert alert-success d-flex align-items-center gap-2 shadow-sm border-0 mb-4 fs-6">
            <i class="bi bi-check-circle-fill fs-5"></i>
            <div><?= htmlspecialchars($mensaje) ?></div>
        </div>
    <?php endif; ?>
    <?php if ($error !== ''): ?>
        <div class="alert alert-danger d-flex align-items-center gap-2 shadow-sm border-0 mb-4 fs-6">
            <i class="bi bi-exclamation-triangle-fill fs-5"></i>
            <div><?= htmlspecialchars($error) ?></div>
        </div>
    <?php endif; ?>

    <?php if (!empty($solicitudesPendientes)): ?>
    <section class="card mb-4 border-warning shadow-sm" style="border-radius: 16px; background: #fffdf7;">
        <div class="card-header bg-warning bg-opacity-10 py-3 px-4 border-bottom border-warning border-opacity-25 d-flex flex-wrap justify-content-between align-items-center gap-2">
            <div class="d-flex align-items-center gap-2">
                <span class="badge bg-warning text-dark p-2 rounded-circle d-inline-flex align-items-center justify-content-center" style="width: 32px; height: 32px;">
                    <i class="bi bi-key-fill"></i>
                </span>
                <div>
                    <h2 class="h6 fw-bold mb-0 text-dark">Solicitudes de Recuperación de Contraseña (Intranet)</h2>
                    <small class="text-muted">Usuarios que solicitaron código de acceso para restablecer su clave</small>
                </div>
            </div>
            <span class="badge bg-warning text-dark px-3 py-2 fw-bold" style="font-size: 0.85rem; border-radius: 20px;">
                <i class="bi bi-clock-history me-1"></i> <?= count($solicitudesPendientes) ?> pendiente(s)
            </span>
        </div>
        <div class="card-body p-0">
            <div class="table-responsive">
                <table class="table align-middle mb-0 bg-transparent">
                    <thead>
                        <tr>
                            <th class="ps-4">Usuario</th>
                            <th>Código de Autorización</th>
                            <th>Hora Solicitud</th>
                            <th>Vencimiento</th>
                            <th class="pe-4 text-end">Acciones</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($solicitudesPendientes as $sol): ?>
                            <?php
                            $solRol = strtolower((string) ($sol['rol'] ?? 'asistente'));
                            $solRolTexto = $solRol === 'hiperadmin' ? 'Hiperadministrador' : ($solRol === 'director' ? 'Director' : 'Asistente');
                            $solRolBadge = $solRol === 'asistente' ? 'bg-secondary-subtle text-secondary-emphasis' : 'bg-primary-subtle text-primary';
                            $waE164 = !empty($sol['telefono']) ? format_phone_e164((string) $sol['telefono']) : '';
                            $waDigits = ltrim($waE164, '+');
                            $waTexto = $waDigits !== ''
                                ? rawurlencode("Hola {$sol['nombres']}, tu código de autorización para restablecer tu contraseña en el Sistema Escolar es: {$sol['codigo']} (válido por 15 minutos).")
                                : '';
                            ?>
                            <tr>
                                <td class="ps-4">
                                    <div class="d-flex align-items-center gap-2 flex-wrap">
                                        <span class="fw-bold text-dark"><?= htmlspecialchars($sol['nombres']) ?></span>
                                        <span class="badge <?= $solRolBadge ?>" style="font-size: 0.7rem;"><?= htmlspecialchars($solRolTexto) ?></span>
                                    </div>
                                    <div class="text-muted small font-monospace"><?= htmlspecialchars($sol['correo']) ?></div>
                                    <?php if (!empty($sol['telefono'])): ?>
                                        <div class="text-primary small font-monospace"><i class="bi bi-phone me-1"></i><?= htmlspecialchars($sol['telefono']) ?></div>
                                    <?php endif; ?>
                                </td>
                                <td>
                                    <div class="d-inline-flex align-items-center gap-2 flex-wrap">
                                        <span class="badge bg-dark font-monospace fs-6 px-3 py-2 shadow-sm" style="letter-spacing: 2px;">
                                            <?= htmlspecialchars($sol['codigo']) ?>
                                        </span>
                                        <button type="button" class="btn btn-sm btn-outline-secondary copy-btn" style="border-radius: 7px;" onclick="copiarCodigo('<?= htmlspecialchars($sol['codigo']) ?>', this)">
                                            <i class="bi bi-clipboard"></i> Copiar
                                        </button>
                                        <?php if ($waDigits !== ''): ?>
                                            <a href="https://wa.me/<?= htmlspecialchars($waDigits) ?>?text=<?= htmlspecialchars($waTexto) ?>" target="_blank" rel="noopener" class="btn btn-sm btn-outline-success" style="border-radius: 7px;" title="Enviar código por WhatsApp">
                                                <i class="bi bi-whatsapp"></i> WhatsApp
                                            </a>
                                        <?php endif; ?>
                                    </div>
                                </td>
                                <td class="small text-muted">
                                    <i class="bi bi-calendar3 me-1"></i> <?= htmlspecialchars(date('d/m/Y H:i', strtotime($sol['creado_en']))) ?>
                                </td>
                                <td>
                                    <?php
                                    $minRestantes = (int) ($sol['min_restantes'] ?? 0);
                                    ?>
                                    <span class="badge bg-danger-subtle text-danger border border-danger-subtle font-monospace">
                                        Expira en <?= $minRestantes ?> min
                                    </span>
                                </td>
                                <td class="pe-4 text-end">
                                    <div class="d-inline-flex gap-2">
                                        <button type="button" class="btn btn-primary btn-sm px-3 fw-semibold d-inline-flex align-items-center gap-1" style="border-radius: 8px;"
                                                onclick="abrirModalReset(<?= (int)$sol['usuario_id'] ?>, '<?= htmlspecialchars(addslashes($sol['nombres'])) ?>', '<?= htmlspecialchars(addslashes($sol['correo'])) ?>')">
                                            <i class="bi bi-shield-lock-fill"></i> Resetear Clave
                                        </button>
                                        <form method="POST" class="d-inline" onsubmit="return confirm('¿Rechazar e invalidar esta solicitud?');">
                                            <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($tokenCsrf) ?>">
                                            <input type="hidden" name="action" value="reject_request">
                                            <input type="hidden" name="solicitud_id" value="<?= (int)$sol['id'] ?>">
                                            <button type="submit" class="btn btn-outline-danger btn-sm" style="border-radius: 8px;" title="Rechazar solicitud">
                                                <i class="bi bi-x-lg"></i>
                                            </button>
                                        </form>
                                    </div>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
            <div class="p-3 bg-light bg-opacity-50 border-top text-muted small d-flex align-items-center gap-2">
                <i class="bi bi-info-circle text-primary"></i>
                <span><strong>¿Cómo funciona la autorización?</strong> El usuario solicita el reseteo desde el login sin ver el código en pantalla. Solo Dirección puede ver aquí el código de 6 dígitos (válido por 15 min, máximo 5 intentos), enviarlo por WhatsApp o hacer clic en <em>Resetear Clave</em> directamente.</span>
            </div>
        </div>
    </section>
    <?php endif; ?>

    <?php if (!empty($verifTelefonosPendientes)): ?>
    <section class="card mb-4 border-info shadow-sm" style="border-radius: 16px; background: #f8fcff;">
        <div class="card-header bg-info bg-opacity-10 py-3 px-4 border-bottom border-info border-opacity-25 d-flex flex-wrap justify-content-between align-items-center gap-2">
            <div>
                <h2 class="h6 fw-bold mb-0 text-dark"><i class="bi bi-phone-vibrate-fill text-info me-1"></i> Verificaciones de Celular Pendientes</h2>
                <small class="text-muted">Envía el código al celular del usuario por WhatsApp o valida directamente su número.</small>
            </div>
            <span class="badge bg-info text-dark px-3 py-2 fw-bold" style="border-radius: 20px;"><?= count($verifTelefonosPendientes) ?> pendiente(s)</span>
        </div>
        <div class="card-body p-0">
            <div class="table-responsive">
                <table class="table align-middle mb-0 bg-transparent">
                    <thead>
                        <tr>
                            <th class="ps-4">Usuario</th>
                            <th>Celular</th>
                            <th>Código OTP</th>
                            <th>Expira</th>
                            <th class="pe-4 text-end">Acciones</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($verifTelefonosPendientes as $vt): ?>
                            <?php
                            $waPhone = ltrim(format_phone_e164((string) $vt['destino']), '+');
                            $waMsg = rawurlencode("I.E. Divino Maestro: Tu código de verificación de celular es {$vt['codigo']}. Válido por 15 minutos.");
                            ?>
                            <tr>
                                <td class="ps-4">
                                    <div class="fw-bold text-dark"><?= htmlspecialchars($vt['nombres']) ?></div>
                                    <div class="text-muted small font-monospace"><?= htmlspecialchars($vt['correo']) ?></div>
                                </td>
                                <td class="font-monospace fw-semibold text-primary"><?= htmlspecialchars($vt['destino']) ?></td>
                                <td>
                                    <div class="d-inline-flex align-items-center gap-2">
                                        <span class="badge bg-dark font-monospace fs-6 px-3 py-2" style="letter-spacing: 2px;"><?= htmlspecialchars($vt['codigo']) ?></span>
                                        <button type="button" class="btn btn-sm btn-outline-secondary" onclick="copiarCodigo('<?= htmlspecialchars($vt['codigo']) ?>', this)">
                                            <i class="bi bi-clipboard"></i> Copiar
                                        </button>
                                    </div>
                                </td>
                                <td><span class="badge bg-danger-subtle text-danger border border-danger-subtle">En <?= (int) $vt['min_restantes'] ?> min</span></td>
                                <td class="pe-4 text-end">
                                    <div class="d-inline-flex gap-2">
                                        <a href="https://wa.me/<?= htmlspecialchars($waPhone) ?>?text=<?= $waMsg ?>" target="_blank" rel="noopener" class="btn btn-sm btn-success fw-semibold" style="border-radius: 8px;">
                                            <i class="bi bi-whatsapp"></i> WhatsApp
                                        </a>
                                        <form method="POST" class="d-inline">
                                            <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($tokenCsrf) ?>">
                                            <input type="hidden" name="action" value="aprobar_verif_telefono">
                                            <input type="hidden" name="verificacion_id" value="<?= (int) $vt['id'] ?>">
                                            <button type="submit" class="btn btn-sm btn-outline-primary fw-semibold" style="border-radius: 8px;">
                                                <i class="bi bi-check2-circle"></i> Aprobar
                                            </button>
                                        </form>
                                    </div>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        </div>
    </section>
    <?php endif; ?>

    <?php if ($usuarioActual): ?>
        <?php
        $miCorreoReal = is_routable_email((string) ($usuarioActual['correo'] ?? ''));
        $miTelefonoOk = !empty($usuarioActual['telefono']);
        $miCorreoVerif = ($usuarioActual['correo_verificado'] === true || $usuarioActual['correo_verificado'] === 't' || $usuarioActual['correo_verificado'] === 1 || $usuarioActual['correo_verificado'] === '1');
        $miTelVerif = ($usuarioActual['telefono_verificado'] === true || $usuarioActual['telefono_verificado'] === 't' || $usuarioActual['telefono_verificado'] === 1 || $usuarioActual['telefono_verificado'] === '1');
        ?>
        <section class="card form-card mb-4 <?= (!$miCorreoReal || !$miTelefonoOk || !$miTelVerif) ? 'border-warning' : '' ?>">
            <div class="card-body p-4">
                <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-3 pb-2 border-bottom">
                    <div>
                        <h2 class="h6 fw-bold mb-0 text-dark d-flex align-items-center gap-2">
                            <i class="bi bi-person-check-fill text-primary"></i> Mi Correo Institucional y Teléfono de Contacto (<?= htmlspecialchars($usuarioActual['nombres']) ?>)
                        </h2>
                        <small class="text-muted">Correo asignado en el sistema y número de celular vinculado.</small>
                    </div>
                    <div class="d-flex flex-wrap align-items-center gap-2">
                        <span class="badge bg-success-subtle text-success border-success-subtle border px-2 py-1">
                            Correo: Asignado
                        </span>
                        <span class="badge <?= $miTelVerif ? 'bg-success-subtle text-success border-success-subtle' : 'bg-warning-subtle text-warning-emphasis border-warning-subtle' ?> border px-2 py-1">
                            Celular: <?= $miTelVerif ? 'Verificado' : 'Sin verificar' ?>
                        </span>
                        <a href="../asistente/verificar_contacto.php" class="btn btn-sm btn-primary fw-semibold" style="border-radius: 8px;">
                            <i class="bi bi-shield-check"></i> Verificar ahora
                        </a>
                    </div>
                </div>
                <form method="POST" class="row g-3 align-items-end">
                    <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($tokenCsrf) ?>">
                    <input type="hidden" name="action" value="update_contact">
                    <input type="hidden" name="usuario_id" value="<?= (int) $usuarioActual['id'] ?>">
                    <div class="col-md-5">
                        <label class="form-label small fw-semibold" for="mi_correo">Correo institucional / acceso <span class="text-danger">*</span></label>
                        <input class="form-control font-monospace" id="mi_correo" name="correo" type="email" maxlength="150" required value="<?= htmlspecialchars($usuarioActual['correo'] ?? '') ?>" placeholder="director@divinomaestro.edu.pe">
                    </div>
                    <div class="col-md-4">
                        <label class="form-label small fw-semibold" for="mi_telefono">Teléfono celular vinculado <span class="text-danger">*</span></label>
                        <input class="form-control font-monospace" id="mi_telefono" name="telefono" type="tel" maxlength="15" inputmode="numeric" required value="<?= htmlspecialchars($usuarioActual['telefono'] ?? '') ?>" placeholder="987654321">
                    </div>
                    <div class="col-md-3">
                        <button type="submit" class="btn btn-outline-primary w-100 fw-semibold d-inline-flex align-items-center justify-content-center gap-1" style="border-radius: 9px;">
                            <i class="bi bi-check2-circle"></i> Actualizar Contacto
                        </button>
                    </div>
                </form>
            </div>
        </section>
    <?php endif; ?>

    <section class="card form-card mb-4">
        <div class="card-body p-4 p-md-5">
            <h2 class="h5 fw-bold mb-3 pb-2 border-bottom text-dark d-flex align-items-center gap-2">
                <i class="bi bi-person-plus-fill text-primary"></i> Registrar Usuario (Asistente, Profesor o Superusuario)
            </h2>
            <form method="POST" class="row g-3">
                <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($tokenCsrf) ?>">
                <input type="hidden" name="action" value="create">
                <div class="col-md-4">
                    <label class="form-label" for="rol_nuevo">Tipo de Cuenta <span class="text-danger">*</span></label>
                    <select class="form-select fw-semibold" id="rol_nuevo" name="rol" required>
                        <option value="asistente" selected>Asistente (Permisos granulares)</option>
                        <option value="profesor">Profesor / Docente (Solo Notas y Asistencia)</option>
                        <option value="hiperadmin">Superusuario (Mismas funciones del Director)</option>
                        <option value="director">Director (Acceso total igual al Director)</option>
                    </select>
                </div>
                <div class="col-md-5">
                    <label class="form-label" for="nombres">Nombre Completo <span class="text-danger">*</span></label>
                    <input class="form-control" id="nombres" name="nombres" maxlength="150" required placeholder="Ej: Juan Silva Morales">
                </div>
                <div class="col-md-3">
                    <label class="form-label" for="sexo_nuevo">Sexo <span class="text-danger">*</span></label>
                    <select class="form-select" id="sexo_nuevo" name="sexo" required>
                        <option value="">Seleccionar...</option>
                        <option value="Masculino">Masculino</option>
                        <option value="Femenino">Femenino</option>
                    </select>
                </div>
                <div class="col-md-4">
                    <label class="form-label" for="correo">Correo de Acceso (creado por administración) <span class="text-danger">*</span></label>
                    <input class="form-control font-monospace" id="correo" name="correo" type="email" maxlength="150" autocomplete="username" required placeholder="usuario@divinomaestro.local">
                    <div class="form-text small">Puedes asignar cualquier correo institucional o interno creado por Dirección.</div>
                </div>
                <div class="col-md-4">
                    <label class="form-label" for="telefono">Teléfono Celular Vinculado <span class="text-danger">*</span></label>
                    <input class="form-control font-monospace" id="telefono" name="telefono" type="tel" maxlength="15" inputmode="numeric" required placeholder="Ej: 987654321">
                    <div class="form-text small">Permite encontrar y verificar la cuenta en caso de olvido de contraseña.</div>
                </div>
                <div class="col-md-4">
                    <label class="form-label" for="password">Contraseña Inicial <span class="text-danger">*</span></label>
                    <input class="form-control font-monospace" id="password" name="password" type="password" minlength="8" autocomplete="new-password" required placeholder="Mínimo 8 caracteres">
                </div>
                <div class="col-12 d-none" id="aviso-profesor">
                    <div class="alert alert-info bg-info-subtle text-info-emphasis border-0 small mb-0 d-flex align-items-center gap-2">
                        <i class="bi bi-mortarboard-fill fs-5"></i>
                        <span><strong>Perfil Docente Restringido:</strong> al crear este profesor se asignarán automáticamente <strong>únicamente</strong> los permisos de <strong>Registrar Calificaciones</strong> y <strong>Registrar Asistencias</strong> para los cursos que se le asignen en <em>Cursos y Periodos</em>.</span>
                    </div>
                </div>
                <div class="col-12 d-none" id="aviso-superusuario">
                    <div class="alert alert-primary bg-primary-subtle text-primary-emphasis border-0 small mb-0 d-flex align-items-center gap-2">
                        <i class="bi bi-shield-fill-check fs-5"></i>
                        <span><strong>Acceso total automático:</strong> este usuario tendrá exactamente las mismas funciones del Director (gestión completa, permisos, auditoría y eliminación de pagos).</span>
                    </div>
                </div>
                <fieldset class="col-12 mt-3" id="bloque-permisos-creacion">
                    <div class="d-flex flex-wrap align-items-center justify-content-between gap-2 mb-3">
                        <div>
                            <legend class="form-label fw-bold fs-6 mb-0 text-dark d-flex align-items-center gap-2">
                                <i class="bi bi-shield-check text-primary"></i> Permisos Granulares
                            </legend>
                            <small class="text-muted">Elige los accesos o selecciona una plantilla rápida según su función:</small>
                        </div>
                        <div class="d-flex flex-wrap gap-1">
                            <span class="small text-muted align-self-center me-1 d-none d-md-inline">Plantillas:</span>
                            <button type="button" class="btn btn-sm btn-outline-primary fw-semibold" onclick="aplicarPlantilla('docente', this.closest('form'))">
                                <i class="bi bi-mortarboard-fill"></i> Docente
                            </button>
                            <button type="button" class="btn btn-sm btn-outline-success fw-semibold" onclick="aplicarPlantilla('caja', this.closest('form'))">
                                <i class="bi bi-cash-stack"></i> Caja / APAFA
                            </button>
                            <button type="button" class="btn btn-sm btn-outline-info fw-semibold" onclick="aplicarPlantilla('secretaria', this.closest('form'))">
                                <i class="bi bi-file-earmark-person"></i> Secretaría
                            </button>
                            <button type="button" class="btn btn-sm btn-outline-dark fw-semibold" onclick="aplicarPlantilla('coordinacion', this.closest('form'))">
                                <i class="bi bi-building-gear"></i> Coordinación
                            </button>
                            <button type="button" class="btn btn-sm btn-outline-secondary" onclick="aplicarPlantilla('ninguno', this.closest('form'))" title="Desmarcar todo">
                                <i class="bi bi-x-circle"></i>
                            </button>
                        </div>
                    </div>

                    <div class="row g-3">
                        <?php foreach ($modulosDef as $modKey => $modInfo): ?>
                            <?php if (empty($permisosAgrupados[$modKey])) continue; ?>
                            <div class="col-lg-6">
                                <div class="modulo-card h-100 p-3 shadow-sm border">
                                    <div class="d-flex align-items-center justify-content-between mb-2 pb-2 border-bottom">
                                        <div class="d-flex align-items-center gap-2">
                                            <span class="badge bg-<?= $modInfo['badge'] ?> bg-opacity-10 text-<?= $modInfo['badge'] ?> p-2 rounded-circle fs-6">
                                                <i class="bi <?= $modInfo['icono'] ?>"></i>
                                            </span>
                                            <div>
                                                <h6 class="fw-bold mb-0 text-dark"><?= htmlspecialchars($modInfo['titulo']) ?></h6>
                                                <small class="text-muted" style="font-size: 0.8rem;"><?= htmlspecialchars($modInfo['desc']) ?></small>
                                            </div>
                                        </div>
                                    </div>
                                    <div class="d-flex flex-column gap-2 mt-2">
                                        <?php foreach ($permisosAgrupados[$modKey] as $permiso): ?>
                                            <label class="permiso-item d-flex align-items-start gap-2 mb-0">
                                                <input class="form-check-input mt-1" type="checkbox" name="permisos[]" 
                                                       value="<?= (int) $permiso['id'] ?>" 
                                                       data-codigo="<?= htmlspecialchars($permiso['codigo']) ?>">
                                                <div class="flex-grow-1">
                                                    <div class="d-flex align-items-center gap-1">
                                                        <i class="bi <?= htmlspecialchars($permiso['icono']) ?> text-secondary small"></i>
                                                        <span class="permiso-titulo fw-bold text-dark small"><?= htmlspecialchars($permiso['nombre']) ?></span>
                                                    </div>
                                                    <small class="text-muted d-block" style="font-size: 0.78rem; line-height: 1.25;"><?= htmlspecialchars($permiso['descripcion']) ?></small>
                                                </div>
                                            </label>
                                        <?php endforeach; ?>
                                    </div>
                                </div>
                            </div>
                        <?php endforeach; ?>
                    </div>
                </fieldset>
                <div class="col-12 pt-3 border-top mt-4">
                    <button class="btn btn-primary d-inline-flex align-items-center gap-2 px-4 py-2 fw-semibold" id="btn-crear-usuario" style="border-radius: 9px; font-size: 1rem;" type="submit">
                        <i class="bi bi-save"></i> Crear Usuario
                    </button>
                </div>
            </form>
        </div>
    </section>

    <section class="card form-card mb-4">
        <div class="card-header bg-white py-3 px-4 border-bottom d-flex flex-wrap justify-content-between align-items-center gap-2">
            <h2 class="h5 fw-bold mb-0 text-dark d-flex align-items-center gap-2">
                <i class="bi bi-shield-fill-check text-primary"></i> Directores y Superusuarios (Acceso Total)
            </h2>
            <span class="badge bg-primary-subtle text-primary border border-primary-subtle px-3 py-1"><?= count($directivos) ?> cuenta(s)</span>
        </div>
        <div class="card-body p-0">
            <div class="table-responsive">
                <table class="table align-middle mb-0">
                    <thead>
                        <tr>
                            <th class="ps-4" style="min-width: 240px;">Usuario</th>
                            <th style="min-width: 170px;">Rol</th>
                            <th style="min-width: 110px;">Acceso</th>
                            <th class="pe-4" style="min-width: 210px;">Acciones</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($directivos as $dir): ?>
                            <?php
                            $dirCorreoVerif = ($dir['correo_verificado'] === true || $dir['correo_verificado'] === 't' || $dir['correo_verificado'] === 1 || $dir['correo_verificado'] === '1');
                            $dirTelVerif = ($dir['telefono_verificado'] === true || $dir['telefono_verificado'] === 't' || $dir['telefono_verificado'] === 1 || $dir['telefono_verificado'] === '1');
                            $esMiCuenta = ((int) $dir['id'] === (int) ($_SESSION['user_id'] ?? 0));
                            $rolDirTexto = $dir['rol'] === 'hiperadmin' ? 'Superusuario (Hiperadmin)' : 'Director';
                            ?>
                            <tr>
                                <td class="ps-4">
                                    <div class="d-flex align-items-center gap-2">
                                        <strong class="text-dark fs-6"><?= htmlspecialchars($dir['nombres']) ?></strong>
                                        <?php if ($esMiCuenta): ?>
                                            <span class="badge bg-info-subtle text-info-emphasis border border-info-subtle" style="font-size: 0.72rem;">Tu cuenta</span>
                                        <?php endif; ?>
                                    </div>
                                    <div class="text-muted small font-monospace mt-1">
                                        <i class="bi bi-envelope me-1"></i><?= htmlspecialchars($dir['correo']) ?>
                                        <?php if ($dirCorreoVerif): ?>
                                            <span class="badge bg-success-subtle text-success border border-success-subtle ms-1" style="font-size: 0.7rem;"><i class="bi bi-patch-check-fill"></i> Verificado</span>
                                        <?php else: ?>
                                            <span class="badge bg-warning-subtle text-warning-emphasis border border-warning-subtle ms-1" style="font-size: 0.7rem;">Sin verificar</span>
                                        <?php endif; ?>
                                        <?php if (!empty($dir['google_sub'])): ?>
                                            <span class="badge bg-light text-dark border ms-1" style="font-size: 0.7rem;" title="<?= htmlspecialchars((string) ($dir['google_email'] ?? '')) ?>"><i class="bi bi-google text-danger"></i> Google</span>
                                        <?php endif; ?>
                                    </div>
                                    <div class="small font-monospace mt-1 <?= !empty($dir['telefono']) ? 'text-primary' : 'text-warning-emphasis' ?>">
                                        <i class="bi bi-phone me-1"></i><?= !empty($dir['telefono']) ? htmlspecialchars($dir['telefono']) : 'Sin teléfono vinculado' ?>
                                        <?php if (!empty($dir['telefono'])): ?>
                                            <span class="badge <?= $dirTelVerif ? 'bg-success-subtle text-success border-success-subtle' : 'bg-warning-subtle text-warning-emphasis border-warning-subtle' ?> border ms-1" style="font-size: 0.7rem;">
                                                <?= $dirTelVerif ? 'Verificado' : 'Sin verificar' ?>
                                            </span>
                                        <?php endif; ?>
                                    </div>
                                </td>
                                <td>
                                    <span class="badge bg-primary-subtle text-primary border border-primary-subtle fw-semibold">
                                        <i class="bi bi-award-fill me-1"></i><?= htmlspecialchars($rolDirTexto) ?>
                                    </span>
                                    <div class="text-muted mt-1" style="font-size: 0.75rem;">Mismas funciones del Director</div>
                                </td>
                                <td>
                                    <span class="badge <?= $dir['estado'] ? 'bg-success-subtle text-success border border-success-subtle' : 'bg-secondary-subtle text-secondary' ?> fs-6">
                                        <?= $dir['estado'] ? 'Activo' : 'Revocado' ?>
                                    </span>
                                </td>
                                <td class="pe-4">
                                    <div class="d-inline-flex flex-wrap gap-2 align-items-center">
                                        <button type="button" class="btn btn-outline-info btn-sm px-3 fw-semibold text-dark" style="border-radius: 8px; font-size: 0.9rem;"
                                                onclick="abrirModalContacto(<?= (int)$dir['id'] ?>, '<?= htmlspecialchars(addslashes($dir['nombres'])) ?>', '<?= htmlspecialchars(addslashes($dir['correo'])) ?>', '<?= htmlspecialchars(addslashes((string) ($dir['telefono'] ?? ''))) ?>', '<?= htmlspecialchars(addslashes((string) ($dir['sexo'] ?? ''))) ?>')">
                                            <i class="bi bi-person-lines-fill"></i> Contacto
                                        </button>
                                        <button type="button" class="btn btn-outline-warning btn-sm px-3 fw-semibold text-dark" style="border-radius: 8px; font-size: 0.9rem;"
                                                onclick="abrirModalReset(<?= (int)$dir['id'] ?>, '<?= htmlspecialchars(addslashes($dir['nombres'])) ?>', '<?= htmlspecialchars(addslashes($dir['correo'])) ?>')">
                                            <i class="bi bi-key-fill text-warning"></i> Cambiar Clave
                                        </button>
                                        <?php if (!$esMiCuenta): ?>
                                            <form method="POST" class="d-inline">
                                                <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($tokenCsrf) ?>">
                                                <input type="hidden" name="usuario_id" value="<?= (int) $dir['id'] ?>">
                                                <?php if ($dir['estado']): ?>
                                                    <input type="hidden" name="action" value="revoke">
                                                    <button class="btn btn-outline-danger btn-sm px-3 fw-semibold" style="border-radius: 8px; font-size: 0.9rem;" type="submit" onclick="return confirm('¿Revocar el acceso de este superusuario?')">
                                                        <i class="bi bi-slash-circle"></i> Revocar
                                                    </button>
                                                <?php else: ?>
                                                    <input type="hidden" name="action" value="restore">
                                                    <button class="btn btn-outline-success btn-sm px-3 fw-semibold" style="border-radius: 8px; font-size: 0.9rem;" type="submit">
                                                        <i class="bi bi-arrow-clockwise"></i> Restaurar
                                                    </button>
                                                <?php endif; ?>
                                            </form>
                                        <?php endif; ?>
                                    </div>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        </div>
    </section>

    <section class="card form-card mb-4">
        <div class="card-header bg-white py-3 px-4 border-bottom d-flex flex-wrap justify-content-between align-items-center gap-2">
            <div>
                <h2 class="h5 fw-bold mb-0 text-dark d-flex align-items-center gap-2">
                    <i class="bi bi-mortarboard-fill text-info"></i> Profesores Registrados (Notas y Asistencia)
                </h2>
                <small class="text-muted">Solo acceden a registrar calificaciones y asistencias de sus cursos asignados.</small>
            </div>
            <div class="d-flex align-items-center gap-2">
                <a href="/asistente/cursos_periodos.php" class="btn btn-sm btn-outline-primary fw-semibold">
                    <i class="bi bi-book-half me-1"></i> Asignar cursos
                </a>
                <span class="badge bg-info-subtle text-info-emphasis border border-info-subtle px-3 py-1"><?= count($profesores) ?> docente(s)</span>
            </div>
        </div>
        <div class="card-body p-0">
            <div class="table-responsive">
                <table class="table align-middle mb-0">
                    <thead>
                        <tr>
                            <th class="ps-4" style="min-width: 220px;">Profesor</th>
                            <th style="min-width: 240px;">Cursos Asignados</th>
                            <th style="min-width: 190px;">Permisos</th>
                            <th style="min-width: 100px;">Acceso</th>
                            <th class="pe-4" style="min-width: 200px;">Acciones</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($profesores as $prof): ?>
                            <?php
                            $profCorreoVerif = ($prof['correo_verificado'] === true || $prof['correo_verificado'] === 't' || $prof['correo_verificado'] === 1 || $prof['correo_verificado'] === '1');
                            $profTelVerif = ($prof['telefono_verificado'] === true || $prof['telefono_verificado'] === 't' || $prof['telefono_verificado'] === 1 || $prof['telefono_verificado'] === '1');
                            $cursosProf = $cursosPorProfesor[(int) $prof['id']] ?? [];
                            $pListProf = array_values($mapa[$prof['id']] ?? []);
                            ?>
                            <tr>
                                <td class="ps-4">
                                    <div class="d-flex align-items-center gap-2">
                                        <strong class="text-dark fs-6"><?= htmlspecialchars($prof['nombres']) ?></strong>
                                        <?php if (!empty($prof['sexo'])): ?>
                                            <span class="badge bg-light text-secondary border" style="font-size: 0.72rem;"><?= htmlspecialchars((string) $prof['sexo']) ?></span>
                                        <?php endif; ?>
                                    </div>
                                    <div class="text-muted small font-monospace mt-1">
                                        <i class="bi bi-envelope me-1"></i><?= htmlspecialchars($prof['correo']) ?>
                                        <?php if ($profCorreoVerif): ?>
                                            <span class="badge bg-success-subtle text-success border border-success-subtle ms-1" style="font-size: 0.7rem;"><i class="bi bi-patch-check-fill"></i> Verificado</span>
                                        <?php endif; ?>
                                    </div>
                                    <div class="small font-monospace mt-1 <?= !empty($prof['telefono']) ? 'text-primary' : 'text-warning-emphasis' ?>">
                                        <i class="bi bi-phone me-1"></i><?= !empty($prof['telefono']) ? htmlspecialchars($prof['telefono']) : 'Sin teléfono' ?>
                                        <?php if ($profTelVerif): ?>
                                            <span class="badge bg-success-subtle text-success border border-success-subtle ms-1" style="font-size: 0.7rem;">Verificado</span>
                                        <?php endif; ?>
                                    </div>
                                </td>
                                <td>
                                    <?php if ($cursosProf): ?>
                                        <div class="d-flex flex-wrap gap-1">
                                            <?php foreach ($cursosProf as $cp): ?>
                                                <span class="badge bg-light text-dark border fw-normal">
                                                    <strong><?= htmlspecialchars($cp['nombre']) ?></strong> · <?= htmlspecialchars($cp['grado']) ?>
                                                </span>
                                            <?php endforeach; ?>
                                        </div>
                                    <?php else: ?>
                                        <span class="text-muted small fst-italic">Sin cursos asignados aún</span>
                                    <?php endif; ?>
                                </td>
                                <td>
                                    <div class="d-flex flex-wrap gap-1">
                                        <?php if ($pListProf): ?>
                                            <?php foreach ($pListProf as $pInfo): ?>
                                                <span class="badge badge-modulo-<?= htmlspecialchars($pInfo['modulo'] ?? 'calificaciones') ?> fw-semibold" style="font-size: 0.76rem;">
                                                    <?= htmlspecialchars($pInfo['nombre']) ?>
                                                </span>
                                            <?php endforeach; ?>
                                        <?php else: ?>
                                            <span class="text-muted small fst-italic">Sin permisos</span>
                                        <?php endif; ?>
                                    </div>
                                </td>
                                <td>
                                    <span class="badge <?= $prof['estado'] ? 'bg-success-subtle text-success border border-success-subtle' : 'bg-secondary-subtle text-secondary' ?> fs-6">
                                        <?= $prof['estado'] ? 'Activo' : 'Revocado' ?>
                                    </span>
                                </td>
                                <td class="pe-4">
                                    <div class="d-inline-flex flex-wrap gap-2 align-items-center">
                                        <button type="button" class="btn btn-outline-info btn-sm px-3 fw-semibold text-dark" style="border-radius: 8px; font-size: 0.9rem;"
                                                onclick="abrirModalContacto(<?= (int) $prof['id'] ?>, '<?= htmlspecialchars(addslashes($prof['nombres'])) ?>', '<?= htmlspecialchars(addslashes($prof['correo'])) ?>', '<?= htmlspecialchars(addslashes((string) ($prof['telefono'] ?? ''))) ?>', '<?= htmlspecialchars(addslashes((string) ($prof['sexo'] ?? ''))) ?>')">
                                            <i class="bi bi-person-lines-fill"></i> Contacto
                                        </button>
                                        <button type="button" class="btn btn-outline-warning btn-sm px-3 fw-semibold text-dark" style="border-radius: 8px; font-size: 0.9rem;"
                                                onclick="abrirModalReset(<?= (int) $prof['id'] ?>, '<?= htmlspecialchars(addslashes($prof['nombres'])) ?>', '<?= htmlspecialchars(addslashes($prof['correo'])) ?>')">
                                            <i class="bi bi-key-fill text-warning"></i> Clave
                                        </button>
                                        <form method="POST" class="d-inline">
                                            <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($tokenCsrf) ?>">
                                            <input type="hidden" name="usuario_id" value="<?= (int) $prof['id'] ?>">
                                            <?php if ($prof['estado']): ?>
                                                <input type="hidden" name="action" value="revoke">
                                                <button class="btn btn-outline-danger btn-sm px-3 fw-semibold" style="border-radius: 8px; font-size: 0.9rem;" type="submit">
                                                    <i class="bi bi-slash-circle"></i> Revocar
                                                </button>
                                            <?php else: ?>
                                                <input type="hidden" name="action" value="restore">
                                                <button class="btn btn-outline-success btn-sm px-3 fw-semibold" style="border-radius: 8px; font-size: 0.9rem;" type="submit">
                                                    <i class="bi bi-arrow-clockwise"></i> Restaurar
                                                </button>
                                            <?php endif; ?>
                                        </form>
                                    </div>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                        <?php if (!$profesores): ?>
                            <tr><td colspan="5" class="text-center text-muted py-4">Todavía no hay profesores registrados. Crea uno arriba seleccionando "Profesor / Docente".</td></tr>
                        <?php endif; ?>
                    </tbody>
                </table>
            </div>
        </div>
    </section>

    <section class="card form-card">
        <div class="card-header bg-white py-3 px-4 border-bottom">
            <h2 class="h5 fw-bold mb-0 text-dark d-flex align-items-center gap-2">
                <i class="bi bi-people-fill text-primary"></i> Asistentes Registrados
            </h2>
        </div>
        <div class="card-body p-0">
            <div class="table-responsive">
                <table class="table align-middle mb-0">
                    <thead>
                        <tr>
                            <th class="ps-4" style="min-width: 220px;">Asistente</th>
                            <th style="min-width: 260px;">Permisos Asignados</th>
                            <th style="min-width: 110px;">Acceso</th>
                            <th class="pe-4" style="min-width: 210px;">Acciones</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($asistentes as $asistente): ?>
                            <tr>
                                <td class="ps-4">
                                    <?php
                                    $asisCorreoVerif = ($asistente['correo_verificado'] === true || $asistente['correo_verificado'] === 't' || $asistente['correo_verificado'] === 1 || $asistente['correo_verificado'] === '1');
                                    $asisTelVerif = ($asistente['telefono_verificado'] === true || $asistente['telefono_verificado'] === 't' || $asistente['telefono_verificado'] === 1 || $asistente['telefono_verificado'] === '1');
                                    ?>
                                    <div class="d-flex align-items-center gap-2">
                                        <strong class="text-dark fs-6"><?= htmlspecialchars($asistente['nombres']) ?></strong>
                                        <?php if (!empty($asistente['sexo'])): ?>
                                            <span class="badge bg-light text-secondary border" style="font-size: 0.72rem;"><?= htmlspecialchars((string) $asistente['sexo']) ?></span>
                                        <?php endif; ?>
                                    </div>
                                    <div class="text-muted small font-monospace mt-1">
                                        <i class="bi bi-envelope me-1"></i><?= htmlspecialchars($asistente['correo']) ?>
                                        <?php if ($asisCorreoVerif): ?>
                                            <span class="badge bg-success-subtle text-success border border-success-subtle ms-1" style="font-size: 0.7rem;"><i class="bi bi-patch-check-fill"></i> Habilitado</span>
                                        <?php endif; ?>
                                        <?php if (!empty($asistente['google_sub'])): ?>
                                            <span class="badge bg-light text-dark border ms-1" style="font-size: 0.7rem;" title="<?= htmlspecialchars((string) ($asistente['google_email'] ?? '')) ?>"><i class="bi bi-google text-danger"></i> Google</span>
                                        <?php endif; ?>
                                    </div>
                                    <div class="small font-monospace mt-1 <?= !empty($asistente['telefono']) ? 'text-primary' : 'text-warning-emphasis' ?>">
                                        <i class="bi bi-phone me-1"></i><?= !empty($asistente['telefono']) ? htmlspecialchars($asistente['telefono']) : 'Sin teléfono vinculado' ?>
                                        <?php if (!empty($asistente['telefono'])): ?>
                                            <?php if ($asisTelVerif): ?>
                                                <span class="badge bg-success-subtle text-success border border-success-subtle ms-1" style="font-size: 0.7rem;"><i class="bi bi-patch-check-fill"></i> Verificado</span>
                                            <?php else: ?>
                                                <span class="badge bg-warning-subtle text-warning-emphasis border border-warning-subtle ms-1" style="font-size: 0.7rem;">Sin verificar</span>
                                            <?php endif; ?>
                                        <?php endif; ?>
                                    </div>
                                </td>
                                <td>
                                    <?php
                                    $pList = array_values($mapa[$asistente['id']] ?? []);
                                    if ($pList): ?>
                                        <div class="d-flex flex-wrap gap-1">
                                            <?php foreach ($pList as $pInfo): 
                                                $mod = $pInfo['modulo'] ?? 'general';
                                                $badgeStyle = "badge-modulo-{$mod}";
                                            ?>
                                                <span class="badge <?= $badgeStyle ?> fw-semibold" style="font-size: 0.78rem;">
                                                    <?= htmlspecialchars($pInfo['nombre']) ?>
                                                </span>
                                            <?php endforeach; ?>
                                        </div>
                                    <?php else: ?>
                                        <span class="text-muted small fst-italic">Sin permisos activos</span>
                                    <?php endif; ?>
                                </td>
                                <td>
                                    <span class="badge <?= $asistente['estado'] ? 'bg-success-subtle text-success border border-success-subtle' : 'bg-secondary-subtle text-secondary' ?> fs-6">
                                        <?= $asistente['estado'] ? 'Activo' : 'Revocado' ?>
                                    </span>
                                </td>
                                <td class="pe-4">
                                    <div class="d-inline-flex flex-wrap gap-2 align-items-center">
                                        <details class="position-relative">
                                            <summary class="btn btn-outline-primary btn-sm px-3 fw-semibold" style="border-radius: 8px; font-size: 0.88rem;">
                                                <i class="bi bi-pencil-square"></i> Permisos (<?= count($pList) ?>)
                                            </summary>
                                            <form method="POST" class="border rounded-3 p-3 mt-2 bg-light shadow-sm text-start" style="min-width: 320px; max-width: 520px;">
                                                <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($tokenCsrf) ?>">
                                                <input type="hidden" name="action" value="update">
                                                <input type="hidden" name="usuario_id" value="<?= (int) $asistente['id'] ?>">
                                                
                                                <div class="d-flex flex-wrap align-items-center justify-content-between gap-1 mb-2 pb-2 border-bottom">
                                                    <span class="fw-bold small text-dark"><i class="bi bi-sliders text-primary"></i> Asignar Rol Rápido:</span>
                                                    <div class="btn-group btn-group-sm">
                                                        <button type="button" class="btn btn-outline-primary py-0 px-2" style="font-size: 0.75rem;" onclick="aplicarPlantilla('docente', this.closest('form'))">Docente</button>
                                                        <button type="button" class="btn btn-outline-success py-0 px-2" style="font-size: 0.75rem;" onclick="aplicarPlantilla('caja', this.closest('form'))">Caja</button>
                                                        <button type="button" class="btn btn-outline-info py-0 px-2" style="font-size: 0.75rem;" onclick="aplicarPlantilla('secretaria', this.closest('form'))">Secretaría</button>
                                                        <button type="button" class="btn btn-outline-dark py-0 px-2" style="font-size: 0.75rem;" onclick="aplicarPlantilla('coordinacion', this.closest('form'))">Coord.</button>
                                                        <button type="button" class="btn btn-outline-secondary py-0 px-2" style="font-size: 0.75rem;" onclick="aplicarPlantilla('ninguno', this.closest('form'))">0</button>
                                                    </div>
                                                </div>

                                                <div class="d-flex flex-column gap-2 mb-3" style="max-height: 280px; overflow-y: auto;">
                                                    <?php foreach ($modulosDef as $modKey => $modInfo): ?>
                                                        <?php if (empty($permisosAgrupados[$modKey])) continue; ?>
                                                        <div class="p-2 border rounded bg-white">
                                                            <div class="fw-bold text-dark small mb-1 pb-1 border-bottom d-flex align-items-center gap-1">
                                                                <i class="bi <?= $modInfo['icono'] ?> text-<?= $modInfo['badge'] ?>"></i>
                                                                <?= htmlspecialchars($modInfo['titulo']) ?>
                                                            </div>
                                                            <?php foreach ($permisosAgrupados[$modKey] as $permiso): ?>
                                                                <?php $isChecked = isset($mapa[$asistente['id']][(int) $permiso['id']]); ?>
                                                                <label class="form-check d-flex align-items-center gap-2 mb-1" style="font-size: 0.82rem;">
                                                                    <input class="form-check-input mt-0" type="checkbox" name="permisos[]" 
                                                                           value="<?= (int) $permiso['id'] ?>" 
                                                                           data-codigo="<?= htmlspecialchars($permiso['codigo']) ?>"
                                                                           <?= $isChecked ? 'checked' : '' ?>>
                                                                    <span class="form-check-label text-dark"><?= htmlspecialchars($permiso['nombre']) ?></span>
                                                                </label>
                                                            <?php endforeach; ?>
                                                        </div>
                                                    <?php endforeach; ?>
                                                </div>
                                                <button class="btn btn-primary btn-sm px-3 py-1 fw-semibold w-100" style="border-radius: 7px; font-size: 0.88rem;" type="submit">
                                                    <i class="bi bi-check2"></i> Guardar Cambios
                                                </button>
                                            </form>
                                        </details>
                                        <button type="button" class="btn btn-outline-info btn-sm px-3 fw-semibold text-dark" style="border-radius: 8px; font-size: 0.9rem;"
                                                onclick="abrirModalContacto(<?= (int)$asistente['id'] ?>, '<?= htmlspecialchars(addslashes($asistente['nombres'])) ?>', '<?= htmlspecialchars(addslashes($asistente['correo'])) ?>', '<?= htmlspecialchars(addslashes((string) ($asistente['telefono'] ?? ''))) ?>', '<?= htmlspecialchars(addslashes((string) ($asistente['sexo'] ?? ''))) ?>')">
                                            <i class="bi bi-person-lines-fill"></i> Contacto
                                        </button>
                                        <button type="button" class="btn btn-outline-warning btn-sm px-3 fw-semibold text-dark" style="border-radius: 8px; font-size: 0.9rem;"
                                                onclick="abrirModalReset(<?= (int)$asistente['id'] ?>, '<?= htmlspecialchars(addslashes($asistente['nombres'])) ?>', '<?= htmlspecialchars(addslashes($asistente['correo'])) ?>')">
                                            <i class="bi bi-key-fill text-warning"></i> Cambiar Clave
                                        </button>
                                        <form method="POST" class="d-inline">
                                            <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($tokenCsrf) ?>">
                                            <input type="hidden" name="usuario_id" value="<?= (int) $asistente['id'] ?>">
                                            <?php if ($asistente['estado']): ?>
                                                <input type="hidden" name="action" value="revoke">
                                                <button class="btn btn-outline-danger btn-sm px-3 fw-semibold" style="border-radius: 8px; font-size: 0.9rem;" type="submit">
                                                    <i class="bi bi-slash-circle"></i> Revocar
                                                </button>
                                            <?php else: ?>
                                                <input type="hidden" name="action" value="restore">
                                                <button class="btn btn-outline-success btn-sm px-3 fw-semibold" style="border-radius: 8px; font-size: 0.9rem;" type="submit">
                                                    <i class="bi bi-arrow-clockwise"></i> Restaurar
                                                </button>
                                            <?php endif; ?>
                                        </form>
                                    </div>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                        <?php if (!$asistentes): ?>
                            <tr><td colspan="4" class="text-center text-muted py-4">Todavía no hay asistentes registrados.</td></tr>
                        <?php endif; ?>
                    </tbody>
                </table>
            </div>
        </div>
    </section>
</main>

<!-- Modal Editar Correo Real y Teléfono Asistente -->
<div class="modal fade" id="editContactModal" tabindex="-1" aria-labelledby="editContactModalLabel" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content border-0 shadow-lg" style="border-radius: 16px; overflow: hidden;">
            <form method="POST">
                <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($tokenCsrf) ?>">
                <input type="hidden" name="action" value="update_contact">
                <input type="hidden" name="usuario_id" id="modalContactUsuarioId" value="">
                <div class="modal-header bg-light border-bottom py-3 px-4">
                    <h5 class="modal-title fw-bold text-dark d-flex align-items-center gap-2 mb-0" id="editContactModalLabel">
                        <i class="bi bi-person-lines-fill text-info"></i> Actualizar Correo y Teléfono
                    </h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Cerrar"></button>
                </div>
                <div class="modal-body p-4">
                    <div class="p-3 mb-3 bg-light rounded-3 border">
                        <div class="text-muted small fw-semibold">Usuario:</div>
                        <div class="fw-bold text-dark fs-6" id="modalContactNombre">-</div>
                    </div>
                    <div class="mb-3">
                        <label class="form-label" for="modalContactSexo">Sexo</label>
                        <select class="form-select" id="modalContactSexo" name="sexo">
                            <option value="">Sin especificar</option>
                            <option value="Masculino">Masculino</option>
                            <option value="Femenino">Femenino</option>
                        </select>
                    </div>
                    <div class="mb-3">
                        <label class="form-label" for="modalContactCorreo">Correo Electrónico <span class="text-danger">*</span></label>
                        <input type="email" class="form-control font-monospace" id="modalContactCorreo" name="correo" maxlength="150" required placeholder="usuario@divinomaestro.local">
                    </div>
                    <div class="mb-2">
                        <label class="form-label" for="modalContactTelefono">Teléfono Celular Vinculado <span class="text-danger">*</span></label>
                        <input type="tel" class="form-control font-monospace" id="modalContactTelefono" name="telefono" maxlength="15" inputmode="numeric" required placeholder="987654321">
                    </div>
                </div>
                <div class="modal-footer border-top bg-light py-3 px-4">
                    <button type="button" class="btn btn-outline-secondary px-3" data-bs-dismiss="modal" style="border-radius: 8px;">Cancelar</button>
                    <button type="submit" class="btn btn-primary px-4 fw-semibold" style="border-radius: 8px;">
                        <i class="bi bi-check-lg me-1"></i> Guardar Contacto
                    </button>
                </div>
            </form>
        </div>
    </div>
</div>

<!-- Modal Reset Contraseña Asistente -->
<div class="modal fade" id="resetPasswordModal" tabindex="-1" aria-labelledby="resetPasswordModalLabel" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content border-0 shadow-lg" style="border-radius: 16px; overflow: hidden;">
            <form method="POST">
                <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($tokenCsrf) ?>">
                <input type="hidden" name="action" value="reset_password">
                <input type="hidden" name="usuario_id" id="modalResetUsuarioId" value="">
                
                <div class="modal-header bg-light border-bottom py-3 px-4">
                    <h5 class="modal-title fw-bold text-dark d-flex align-items-center gap-2 mb-0" id="resetPasswordModalLabel">
                        <i class="bi bi-shield-lock-fill text-warning"></i> Restablecer Contraseña
                    </h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Cerrar"></button>
                </div>
                <div class="modal-body p-4">
                    <div class="p-3 mb-3 bg-light rounded-3 border">
                        <div class="text-muted small fw-semibold">Usuario:</div>
                        <div class="fw-bold text-dark fs-6" id="modalResetNombre">-</div>
                        <div class="text-muted small font-monospace" id="modalResetCorreo">-</div>
                    </div>
                    
                    <div class="mb-3">
                        <label class="form-label" for="modalNewPassword">Nueva Contraseña <span class="text-danger">*</span></label>
                        <div class="input-group">
                            <input type="text" class="form-control font-monospace" id="modalNewPassword" name="new_password" minlength="8" required placeholder="Mínimo 8 caracteres">
                            <button class="btn btn-outline-secondary d-inline-flex align-items-center gap-1" type="button" onclick="generarPasswordSegura()" title="Generar clave aleatoria">
                                <i class="bi bi-shuffle"></i> Generar
                            </button>
                        </div>
                    </div>
                    <div class="mb-3">
                        <label class="form-label" for="modalConfirmPassword">Confirmar Contraseña <span class="text-danger">*</span></label>
                        <input type="text" class="form-control font-monospace" id="modalConfirmPassword" name="confirm_password" minlength="8" required placeholder="Repite la contraseña">
                    </div>
                    <div class="alert alert-info py-2 px-3 small mb-0 d-flex align-items-center gap-2 border-0">
                        <i class="bi bi-info-circle-fill fs-6"></i>
                        <span>La clave se actualizará de inmediato y se completarán las solicitudes pendientes del usuario.</span>
                    </div>
                </div>
                <div class="modal-footer border-top bg-light py-3 px-4">
                    <button type="button" class="btn btn-outline-secondary px-3" data-bs-dismiss="modal" style="border-radius: 8px;">Cancelar</button>
                    <button type="submit" class="btn btn-primary px-4 fw-semibold" style="border-radius: 8px;">
                        <i class="bi bi-check-lg me-1"></i> Guardar Nueva Contraseña
                    </button>
                </div>
            </form>
        </div>
    </div>
</div>

<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/js/bootstrap.bundle.min.js"></script>
<script src="../assets/js/permisos.js" defer></script>
</body>
</html>
