<?php
/**
 * Servicio de Plantillas, Exportación Pre-llenada e Importación Masiva desde Excel (.xlsx / .csv)
 * Diseñado para registro offline (cuando no hay internet o fluido eléctrico) y posterior carga al sistema.
 */

require_once __DIR__ . '/excel_service.php';
require_once __DIR__ . '/persona_service.php';

/**
 * Catálogo de criterios soportados para exportación e importación Excel.
 */
function excel_criterios_catalogo(): array
{
    return [
        'matriculas' => [
            'titulo' => 'Matrículas Escolares',
            'permiso' => 'p_matricular',
            'icono' => 'bi-journal-bookmark-fill',
            'descripcion' => 'Registra matrículas nuevas o ratificaciones con alumno, aula y apoderado.',
            'headers' => [
                'dni_estudiante', 'nombres', 'apellido_paterno', 'apellido_materno', 'sexo', 'correo_estudiante',
                'anio', 'nivel', 'grado', 'seccion', 'apoderado_principal',
                'padre_dni', 'padre_nombres', 'padre_apellido_paterno', 'padre_apellido_materno', 'padre_celular',
                'madre_dni', 'madre_nombres', 'madre_apellido_paterno', 'madre_apellido_materno', 'madre_celular',
                'emergencia_dni', 'emergencia_nombres', 'emergencia_apellido_paterno', 'emergencia_apellido_materno', 'emergencia_parentesco', 'emergencia_sexo', 'emergencia_celular',
            ],
            'text_columns' => [0, 11, 15, 16, 20, 21, 27],
        ],
        'estudiantes' => [
            'titulo' => 'Estudiantes',
            'permiso' => 'p_estudiantes',
            'icono' => 'bi-mortarboard-fill',
            'descripcion' => 'Registra o actualiza datos personales, sexo, correo y estado académico.',
            'headers' => ['dni', 'nombres', 'apellido_paterno', 'apellido_materno', 'sexo', 'correo', 'fecha_nacimiento', 'estado_academico'],
            'text_columns' => [0],
        ],
        'padres' => [
            'titulo' => 'Padres y Apoderados',
            'permiso' => 'p_padres',
            'icono' => 'bi-people-fill',
            'descripcion' => 'Registra o actualiza padres/tutores, sexo, tarjetas APAFA y su vínculo con el estudiante.',
            'headers' => [
                'dni_estudiante', 'tipo', 'parentesco', 'es_apoderado',
                'dni_responsable', 'nombres', 'apellido_paterno', 'apellido_materno', 'sexo',
                'celular', 'direccion', 'correo', 'nro_tarjeta_apafa', 'cuota_apafa',
            ],
            'text_columns' => [0, 4, 9, 12],
        ],
        'calificaciones' => [
            'titulo' => 'Calificaciones y Notas',
            'permiso' => 'p_calificar',
            'icono' => 'bi-pencil-square',
            'descripcion' => 'Llena notas literales (AD, A, B, C) por aula, curso y periodo sin conexión.',
            'headers' => ['anio', 'nivel', 'grado', 'seccion', 'curso', 'periodo', 'dni_estudiante', 'estudiante_referencia', 'nota', 'observacion'],
            'text_columns' => [6],
        ],
        'pagos' => [
            'titulo' => 'Pagos y Cobranzas',
            'permiso' => 'p_cobrar',
            'icono' => 'bi-cash-coin',
            'descripcion' => 'Registra abonos y cobranzas offline para cargarlas luego al módulo de Caja.',
            'headers' => ['anio', 'dni_estudiante', 'estudiante_referencia', 'concepto', 'monto_total', 'abono', 'fecha_pago', 'nro_recibo', 'talonario', 'entregado_por', 'observacion'],
            'text_columns' => [1, 7, 8],
        ],
    ];
}

/**
 * Normaliza un texto para comparación tolerante (mayúsculas/minúsculas y tildes).
 */
function excel_norm_texto(string $value): string
{
    $text = mb_strtolower(trim($value), 'UTF-8');
    $text = strtr($text, [
        'á' => 'a', 'é' => 'e', 'í' => 'i', 'ó' => 'o', 'ú' => 'u', 'ü' => 'u',
        'à' => 'a', 'è' => 'e', 'ì' => 'i', 'ò' => 'o', 'ù' => 'u',
    ]);
    return preg_replace('/\s+/', ' ', $text) ?? $text;
}

/**
 * Convierte un texto de celda a mayúsculas limpias.
 */
function excel_upper(string $value): string
{
    return mb_strtoupper(trim($value), 'UTF-8');
}

/**
 * Carga todos los catálogos académicos y financieros necesarios para validar o generar plantillas.
 */
function excel_cargar_catalogos(PDO $pdo): array
{
    $anios = $pdo->query('SELECT id, anio, activo FROM anio ORDER BY anio DESC')->fetchAll();
    $niveles = $pdo->query('SELECT id, nombre FROM nivel ORDER BY id')->fetchAll();
    $grados = $pdo->query(
        'SELECT g.id, g.nivel_id, g.numero, g.nombre, n.nombre AS nivel_nombre
         FROM grado g
         JOIN nivel n ON n.id = g.nivel_id
         WHERE g.activo = TRUE
         ORDER BY n.id, g.numero'
    )->fetchAll();
    $secciones = $pdo->query('SELECT id, nombre FROM seccion WHERE activo = TRUE ORDER BY nombre')->fetchAll();
    $aulas = $pdo->query(
        'SELECT gs.id AS grado_seccion_id, gs.grado_id, gs.seccion_id,
                g.nivel_id, g.numero AS grado_numero, g.nombre AS grado_nombre,
                n.nombre AS nivel_nombre, s.nombre AS seccion_nombre
         FROM grado_seccion gs
         JOIN grado g ON g.id = gs.grado_id
         JOIN nivel n ON n.id = g.nivel_id
         JOIN seccion s ON s.id = gs.seccion_id
         WHERE gs.activo = TRUE AND g.activo = TRUE AND s.activo = TRUE
         ORDER BY n.id, g.numero, s.nombre'
    )->fetchAll();
    try {
        $cursos = $pdo->query('SELECT id, nombre, grado, profesor_id FROM curso WHERE activo = TRUE ORDER BY grado, nombre')->fetchAll();
    } catch (Throwable) {
        $cursos = $pdo->query('SELECT id, nombre, grado FROM curso WHERE activo = TRUE ORDER BY grado, nombre')->fetchAll();
    }
    $periodos = $pdo->query('SELECT id, nombre, fecha_inicio, fecha_fin FROM periodo_academico WHERE activo = TRUE ORDER BY fecha_inicio DESC, id DESC')->fetchAll();
    $conceptos = $pdo->query('SELECT id, descripcion, monto_default, tipo_cobro FROM concepto_pago WHERE activo = TRUE ORDER BY descripcion')->fetchAll();

    return compact('anios', 'niveles', 'grados', 'secciones', 'aulas', 'cursos', 'periodos', 'conceptos');
}

/**
 * Busca una combinación válida de aula (nivel + grado + sección) de forma tolerante.
 */
function excel_resolver_aula(array $aulas, string $nivelTexto, string $gradoTexto, string $seccionTexto): ?array
{
    $niv = excel_norm_texto($nivelTexto);
    $gra = excel_norm_texto($gradoTexto);
    $sec = excel_norm_texto($seccionTexto);
    if ($niv === '' || $gra === '' || $sec === '') {
        return null;
    }

    foreach ($aulas as $aula) {
        if (excel_norm_texto($aula['nivel_nombre']) !== $niv) {
            continue;
        }
        if (excel_norm_texto($aula['seccion_nombre']) !== $sec) {
            continue;
        }
        $aulaGrado = excel_norm_texto($aula['grado_nombre']);
        $aulaNumero = (string) $aula['grado_numero'];
        $soloDigitos = preg_replace('/[^0-9]/', '', $gra) ?? '';
        if ($aulaGrado === $gra || $aulaNumero === $gra || ($soloDigitos !== '' && $aulaNumero === $soloDigitos)) {
            return $aula;
        }
    }

    return null;
}

/**
 * Construye los datos y descarga la plantilla Excel (.xlsx) para el criterio seleccionado.
 */
function excel_descargar_plantilla(PDO $pdo, string $criterio, array $filtros): void
{
    $catalogoCriterios = excel_criterios_catalogo();
    if (!isset($catalogoCriterios[$criterio])) {
        throw new InvalidArgumentException('Criterio de plantilla no válido.');
    }

    $meta = $catalogoCriterios[$criterio];
    $catalogos = excel_cargar_catalogos($pdo);

    $modo = ($filtros['modo'] ?? 'vacia') === 'con_datos' ? 'con_datos' : 'vacia';
    $anioFiltro = filter_var($filtros['anio'] ?? null, FILTER_VALIDATE_INT) ?: (int) date('Y');
    $nivelId = filter_var($filtros['nivel_id'] ?? null, FILTER_VALIDATE_INT) ?: null;
    $gradoId = filter_var($filtros['grado_id'] ?? null, FILTER_VALIDATE_INT) ?: null;
    $seccionId = filter_var($filtros['seccion_id'] ?? null, FILTER_VALIDATE_INT) ?: null;
    $cursoId = filter_var($filtros['curso_id'] ?? null, FILTER_VALIDATE_INT) ?: null;
    $periodoId = filter_var($filtros['periodo_id'] ?? null, FILTER_VALIDATE_INT) ?: null;
    $conceptoId = filter_var($filtros['concepto_id'] ?? null, FILTER_VALIDATE_INT) ?: null;

    // Resolver textos de filtros para prellenar filas útiles
    $cursoSeleccionado = '';
    foreach ($catalogos['cursos'] as $c) {
        if ((int) $c['id'] === $cursoId) {
            $cursoSeleccionado = $c['nombre'];
            break;
        }
    }
    $periodoSeleccionado = '';
    foreach ($catalogos['periodos'] as $p) {
        if ((int) $p['id'] === $periodoId) {
            $periodoSeleccionado = $p['nombre'];
            break;
        }
    }
    $conceptoSeleccionado = '';
    $conceptoMonto = '';
    foreach ($catalogos['conceptos'] as $cp) {
        if ((int) $cp['id'] === $conceptoId) {
            $conceptoSeleccionado = $cp['descripcion'];
            $conceptoMonto = $cp['monto_default'] !== null ? number_format((float) $cp['monto_default'], 2, '.', '') : '';
            break;
        }
    }

    $rows = [];
    if ($modo === 'con_datos') {
        $conds = [];
        $params = [];
        if ($criterio !== 'estudiantes') {
            $conds[] = 'a.anio = :anio';
            $params['anio'] = $anioFiltro;
        } else {
            if ($anioFiltro) {
                $conds[] = '(a.anio = :anio OR a.anio IS NULL)';
                $params['anio'] = $anioFiltro;
            }
        }
        if ($nivelId) {
            $conds[] = 'm.nivel_id = :nivel_id';
            $params['nivel_id'] = $nivelId;
        }
        if ($gradoId) {
            $conds[] = 'gs.grado_id = :grado_id';
            $params['grado_id'] = $gradoId;
        }
        if ($seccionId) {
            $conds[] = 'gs.seccion_id = :seccion_id';
            $params['seccion_id'] = $seccionId;
        }
        $whereSql = $conds ? 'WHERE ' . implode(' AND ', $conds) : '';

        if ($criterio === 'matriculas') {
            $sql = "
                SELECT e.dni, e.nombres, e.apellido_paterno, e.apellido_materno, e.sexo, e.correo,
                       a.anio, n.nombre AS nivel, g.nombre AS grado, s.nombre AS seccion,
                       MAX(CASE WHEN er.tipo = 'padre' THEN r.dni END) AS padre_dni,
                       MAX(CASE WHEN er.tipo = 'padre' THEN r.nombres END) AS padre_nombres,
                       MAX(CASE WHEN er.tipo = 'padre' THEN r.apellido_paterno END) AS padre_ap,
                       MAX(CASE WHEN er.tipo = 'padre' THEN r.apellido_materno END) AS padre_am,
                       MAX(CASE WHEN er.tipo = 'padre' THEN r.celular END) AS padre_cel,
                       MAX(CASE WHEN er.tipo = 'madre' THEN r.dni END) AS madre_dni,
                       MAX(CASE WHEN er.tipo = 'madre' THEN r.nombres END) AS madre_nombres,
                       MAX(CASE WHEN er.tipo = 'madre' THEN r.apellido_paterno END) AS madre_ap,
                       MAX(CASE WHEN er.tipo = 'madre' THEN r.apellido_materno END) AS madre_am,
                       MAX(CASE WHEN er.tipo = 'madre' THEN r.celular END) AS madre_cel,
                       MAX(CASE WHEN er.tipo IN ('emergencia', 'otro') THEN r.dni END) AS em_dni,
                       MAX(CASE WHEN er.tipo IN ('emergencia', 'otro') THEN r.nombres END) AS em_nombres,
                       MAX(CASE WHEN er.tipo IN ('emergencia', 'otro') THEN r.apellido_paterno END) AS em_ap,
                       MAX(CASE WHEN er.tipo IN ('emergencia', 'otro') THEN r.apellido_materno END) AS em_am,
                       MAX(CASE WHEN er.tipo IN ('emergencia', 'otro') THEN er.parentesco END) AS em_par,
                       MAX(CASE WHEN er.tipo IN ('emergencia', 'otro') THEN r.sexo END) AS em_sexo,
                       MAX(CASE WHEN er.tipo IN ('emergencia', 'otro') THEN r.celular END) AS em_cel,
                       MAX(CASE WHEN er.es_apoderado THEN er.tipo END) AS tipo_apoderado
                FROM matricula m
                JOIN anio a ON a.id = m.anio_id
                JOIN estudiante e ON e.id = m.estudiante_id
                JOIN nivel n ON n.id = m.nivel_id
                JOIN grado_seccion gs ON gs.id = m.grado_seccion_id
                JOIN grado g ON g.id = gs.grado_id
                JOIN seccion s ON s.id = gs.seccion_id
                LEFT JOIN estudiante_responsable er ON er.estudiante_id = e.id
                LEFT JOIN responsable r ON r.id = er.responsable_id
                $whereSql
                GROUP BY e.id, a.anio, n.id, n.nombre, g.numero, g.nombre, s.nombre
                ORDER BY n.id, g.numero, s.nombre, e.apellido_paterno, e.apellido_materno, e.nombres
            ";
            $stmt = $pdo->prepare($sql);
            $stmt->execute($params);
            foreach ($stmt->fetchAll() as $r) {
                $apType = strtoupper((string) ($r['tipo_apoderado'] ?: 'PADRE'));
                if (!in_array($apType, ['PADRE', 'MADRE', 'EMERGENCIA'], true)) {
                    $apType = 'EMERGENCIA';
                }
                $rows[] = [
                    $r['dni'], $r['nombres'], $r['apellido_paterno'], $r['apellido_materno'],
                    $r['sexo'] ?? '', $r['correo'] ?? '',
                    (int) $r['anio'], $r['nivel'], $r['grado'], $r['seccion'], $apType,
                    $r['padre_dni'] ?? '', $r['padre_nombres'] ?? '', $r['padre_ap'] ?? '', $r['padre_am'] ?? '', $r['padre_cel'] ?? '',
                    $r['madre_dni'] ?? '', $r['madre_nombres'] ?? '', $r['madre_ap'] ?? '', $r['madre_am'] ?? '', $r['madre_cel'] ?? '',
                    $r['em_dni'] ?? '', $r['em_nombres'] ?? '', $r['em_ap'] ?? '', $r['em_am'] ?? '', $r['em_par'] ?? '', $r['em_sexo'] ?? '', $r['em_cel'] ?? '',
                ];
            }
        } elseif ($criterio === 'estudiantes') {
            $sql = "
                SELECT DISTINCT
                       e.id, e.dni, e.nombres, e.apellido_paterno, e.apellido_materno, e.sexo, e.correo, e.fecha_nacimiento, e.estado_academico
                FROM estudiante e
                LEFT JOIN matricula m ON m.estudiante_id = e.id
                LEFT JOIN anio a ON a.id = m.anio_id
                LEFT JOIN grado_seccion gs ON gs.id = m.grado_seccion_id
                $whereSql
                ORDER BY e.apellido_paterno, e.apellido_materno, e.nombres
            ";
            $stmt = $pdo->prepare($sql);
            $stmt->execute($params);
            foreach ($stmt->fetchAll() as $r) {
                $rows[] = [
                    $r['dni'], $r['nombres'], $r['apellido_paterno'], $r['apellido_materno'],
                    $r['sexo'] ?? '', $r['correo'] ?? '',
                    $r['fecha_nacimiento'] ?? '', $r['estado_academico'] ?? 'Activo',
                ];
            }
        } elseif ($criterio === 'padres') {
            $sql = "
                SELECT e.dni AS estudiante_dni, er.tipo, er.parentesco, er.es_apoderado,
                       r.dni, r.nombres, r.apellido_paterno, r.apellido_materno, r.sexo,
                       r.celular, r.direccion, r.correo, r.nro_tarjeta_apafa, r.cuota_apafa
                FROM estudiante_responsable er
                JOIN estudiante e ON e.id = er.estudiante_id
                JOIN responsable r ON r.id = er.responsable_id
                JOIN matricula m ON m.estudiante_id = e.id
                JOIN anio a ON a.id = m.anio_id
                JOIN grado_seccion gs ON gs.id = m.grado_seccion_id
                $whereSql
                ORDER BY e.apellido_paterno, e.nombres, er.es_apoderado DESC
            ";
            $stmt = $pdo->prepare($sql);
            $stmt->execute($params);
            foreach ($stmt->fetchAll() as $r) {
                $rows[] = [
                    $r['estudiante_dni'], $r['tipo'], $r['parentesco'], !empty($r['es_apoderado']) ? 'SI' : 'NO',
                    $r['dni'], $r['nombres'], $r['apellido_paterno'], $r['apellido_materno'] ?? '', $r['sexo'] ?? '',
                    $r['celular'] ?? '', $r['direccion'] ?? '', $r['correo'] ?? '',
                    $r['nro_tarjeta_apafa'] ?? '', $r['cuota_apafa'] !== null ? (string) $r['cuota_apafa'] : '',
                ];
            }
        } elseif ($criterio === 'calificaciones' || $criterio === 'pagos') {
            $sql = "
                SELECT a.anio, n.nombre AS nivel, g.nombre AS grado, s.nombre AS seccion,
                       e.dni, CONCAT_WS(' ', e.apellido_paterno, e.apellido_materno, e.nombres) AS estudiante_ref
                FROM matricula m
                JOIN anio a ON a.id = m.anio_id
                JOIN estudiante e ON e.id = m.estudiante_id
                JOIN nivel n ON n.id = m.nivel_id
                JOIN grado_seccion gs ON gs.id = m.grado_seccion_id
                JOIN grado g ON g.id = gs.grado_id
                JOIN seccion s ON s.id = gs.seccion_id
                $whereSql
                AND m.estado = 'Activa'
                ORDER BY n.id, g.numero, s.nombre, e.apellido_paterno, e.apellido_materno, e.nombres
            ";
            $stmt = $pdo->prepare($sql);
            $stmt->execute($params);
            foreach ($stmt->fetchAll() as $r) {
                if ($criterio === 'calificaciones') {
                    $rows[] = [
                        (int) $r['anio'], $r['nivel'], $r['grado'], $r['seccion'],
                        $cursoSeleccionado, $periodoSeleccionado,
                        $r['dni'], $r['estudiante_ref'], '', '',
                    ];
                } else {
                    $rows[] = [
                        (int) $r['anio'], $r['dni'], $r['estudiante_ref'],
                        $conceptoSeleccionado, $conceptoMonto, '', date('Y-m-d'), '', '', '', '',
                    ];
                }
            }
        }
    }

    // Filtrar cursos sugeridos por grado o nivel seleccionado (y por profesor si corresponde)
    $nivelFiltroTexto = '';
    if ($nivelId) {
        foreach ($catalogos['niveles'] as $niv) {
            if ((int) $niv['id'] === $nivelId) {
                $nivelFiltroTexto = $niv['nombre'];
                break;
            }
        }
    }
    $gradoFiltroObj = null;
    if ($gradoId) {
        foreach ($catalogos['grados'] as $gr) {
            if ((int) $gr['id'] === $gradoId) {
                $gradoFiltroObj = $gr;
                if ($nivelFiltroTexto === '') {
                    $nivelFiltroTexto = $gr['nivel_nombre'];
                }
                break;
            }
        }
    }

    $esProfesor = strtolower((string) ($_SESSION['rol'] ?? '')) === 'profesor';
    $uidActual = (int) ($_SESSION['user_id'] ?? 0);
    $cursosSugeridos = array_values(array_filter($catalogos['cursos'], static function (array $c) use ($gradoFiltroObj, $nivelFiltroTexto, $esProfesor, $uidActual): bool {
        if ($esProfesor && (int) ($c['profesor_id'] ?? 0) !== $uidActual) {
            return false;
        }
        $cGradoNorm = excel_norm_texto((string) $c['grado']);
        if ($gradoFiltroObj !== null) {
            $pref = excel_norm_texto($gradoFiltroObj['nivel_nombre'] . ' - ' . $gradoFiltroObj['grado_nombre']);
            $soloGrado = excel_norm_texto($gradoFiltroObj['grado_nombre']);
            return $cGradoNorm === $pref
                || $cGradoNorm === $soloGrado
                || (str_contains($cGradoNorm, excel_norm_texto($gradoFiltroObj['nivel_nombre']))
                    && str_contains($cGradoNorm, $soloGrado));
        }
        if ($nivelFiltroTexto !== '') {
            return str_contains($cGradoNorm, excel_norm_texto($nivelFiltroTexto));
        }
        return true;
    }));

    // Hoja 2: Catálogos válidos, instrucciones y listas desplegables nativas para Excel
    $refRows = [
        ['INSTRUCCIONES', '1. Llene la hoja "Datos" sin cambiar los nombres de las columnas de la fila 1.', ''],
        ['INSTRUCCIONES', '2. Los DNI deben tener 8 dígitos y los celulares 9 dígitos. No borre el cero inicial.', ''],
        ['INSTRUCCIONES', '3. En las celdas con lista desplegable, haz clic en la flecha para elegir valores sugeridos válidos.', ''],
        ['', '', ''],
        ['AÑOS ACTIVOS', implode(', ', array_map(static fn ($a) => (string) $a['anio'], array_filter($catalogos['anios'], static fn ($a) => !empty($a['activo'])))), 'Ejemplo: ' . date('Y')],
    ];

    foreach ($catalogos['niveles'] as $niv) {
        $gradosNivel = array_values(array_filter($catalogos['grados'], static fn ($g) => (int) $g['nivel_id'] === (int) $niv['id']));
        $refRows[] = [
            'NIVEL Y GRADOS',
            $niv['nombre'],
            implode(', ', array_map(static fn ($g) => $g['nombre'], $gradosNivel)),
        ];
    }
    $refRows[] = ['SECCIONES VÁLIDAS', implode(', ', array_column($catalogos['secciones'], 'nombre')), ''];

    if ($criterio === 'estudiantes') {
        $refRows[] = ['SEXO VÁLIDO', 'Masculino, Femenino', 'Opcional; también acepta M / F'];
        $refRows[] = ['ESTADOS ACADÉMICOS', 'Activo, Retirado, Trasladado, Promoción, Promovido, Repitente, Recuperación', 'Por defecto: Activo'];
    } elseif ($criterio === 'padres') {
        $refRows[] = ['SEXO VÁLIDO', 'Masculino, Femenino', 'Para padre/madre se asigna automáticamente si queda vacío'];
        $refRows[] = ['TIPO DE VÍNCULO', 'padre, madre, emergencia, otro', 'Solo puede haber un padre, una madre y un apoderado principal (SI).'];
    } elseif ($criterio === 'calificaciones') {
        $refRows[] = ['ESCALA DE NOTAS', 'AD, A, B, C', 'Use únicamente letras oficiales'];
        $refRows[] = ['PERIODOS ACTIVOS', implode(' | ', array_column($catalogos['periodos'], 'nombre')), 'Disponible en desplegable columna "periodo"'];
        foreach ($cursosSugeridos as $c) {
            $refRows[] = ['CURSO VÁLIDO', $c['nombre'], 'Grado: ' . $c['grado']];
        }
    } elseif ($criterio === 'pagos') {
        foreach ($catalogos['conceptos'] as $cp) {
            $tarifa = $cp['monto_default'] !== null ? 'S/ ' . number_format((float) $cp['monto_default'], 2) : 'Tarifa variable';
            $refRows[] = ['CONCEPTO DE PAGO', $cp['descripcion'], $tarifa . ' (' . $cp['tipo_cobro'] . ')'];
        }
    } elseif ($criterio === 'matriculas') {
        $refRows[] = ['SEXO VÁLIDO', 'Masculino, Femenino', 'Para estudiante y contacto de emergencia'];
        $refRows[] = ['APODERADO PRINCIPAL', 'PADRE, MADRE o EMERGENCIA', 'Debe coincidir con el bloque cuyos datos fueron llenados.'];
    }

    // Columnas dedicadas (D, E, F...) en Catalogos_Instrucciones para rangos exactos de listas desplegables en Excel
    $cursosNombresUnicos = [];
    foreach ($cursosSugeridos as $cs) {
        $nom = trim((string) $cs['nombre']);
        if ($nom !== '' && !in_array($nom, $cursosNombresUnicos, true)) {
            $cursosNombresUnicos[] = $nom;
        }
    }
    $periodosLista = array_values(array_filter(array_map(static fn ($p) => trim((string) $p['nombre']), $catalogos['periodos'])));
    $nivelesLista = array_values(array_filter(array_map(static fn ($n) => trim((string) $n['nombre']), $catalogos['niveles'])));
    $seccionesLista = array_values(array_filter(array_map(static fn ($s) => trim((string) $s['nombre']), $catalogos['secciones'])));
    $gradosLista = [];
    foreach ($catalogos['grados'] as $gr) {
        if ($nivelFiltroTexto !== '' && excel_norm_texto($gr['nivel_nombre']) !== excel_norm_texto($nivelFiltroTexto)) {
            continue;
        }
        $gNom = trim((string) $gr['nombre']);
        if ($gNom !== '' && !in_array($gNom, $gradosLista, true)) {
            $gradosLista[] = $gNom;
        }
    }

    $maxExtraListLen = max(
        count($refRows),
        count($cursosNombresUnicos),
        count($periodosLista),
        count($nivelesLista),
        count($gradosLista),
        count($seccionesLista)
    );
    for ($i = 0; $i < $maxExtraListLen; $i++) {
        if (!isset($refRows[$i])) {
            $refRows[$i] = ['', '', ''];
        }
        $refRows[$i][3] = $cursosNombresUnicos[$i] ?? '';
        $refRows[$i][4] = $periodosLista[$i] ?? '';
        $refRows[$i][5] = $nivelesLista[$i] ?? '';
        $refRows[$i][6] = $gradosLista[$i] ?? '';
        $refRows[$i][7] = $seccionesLista[$i] ?? '';
    }

    $maxValidationRow = max(200, count($rows) + 50);
    $validations = [];
    if ($criterio === 'calificaciones') {
        if (!empty($nivelesLista)) {
            $validations[] = [
                'sqref' => "B2:B{$maxValidationRow}",
                'formula1' => "'Catalogos_Instrucciones'!\$F\$2:\$F\$" . (count($nivelesLista) + 1),
                'prompt_title' => 'Nivel educativo',
                'prompt' => 'Selecciona un nivel oficial de la institución.',
            ];
        }
        if (!empty($gradosLista)) {
            $validations[] = [
                'sqref' => "C2:C{$maxValidationRow}",
                'formula1' => "'Catalogos_Instrucciones'!\$G\$2:\$G\$" . (count($gradosLista) + 1),
                'prompt_title' => 'Grado',
                'prompt' => 'Selecciona un grado válido.',
            ];
        }
        if (!empty($seccionesLista)) {
            $validations[] = [
                'sqref' => "D2:D{$maxValidationRow}",
                'formula1' => "'Catalogos_Instrucciones'!\$H\$2:\$H\$" . (count($seccionesLista) + 1),
                'prompt_title' => 'Sección',
                'prompt' => 'Selecciona una sección activa.',
            ];
        }
        if (!empty($cursosNombresUnicos)) {
            $validations[] = [
                'sqref' => "E2:E{$maxValidationRow}",
                'formula1' => "'Catalogos_Instrucciones'!\$D\$2:\$D\$" . (count($cursosNombresUnicos) + 1),
                'prompt_title' => 'Curso sugerido',
                'prompt' => 'Cursos registrados según el grado/nivel seleccionado.',
            ];
        }
        if (!empty($periodosLista)) {
            $validations[] = [
                'sqref' => "F2:F{$maxValidationRow}",
                'formula1' => "'Catalogos_Instrucciones'!\$E\$2:\$E\$" . (count($periodosLista) + 1),
                'prompt_title' => 'Periodo académico',
                'prompt' => 'Selecciona un periodo activo de evaluación.',
            ];
        }
        $validations[] = [
            'sqref' => "I2:I{$maxValidationRow}",
            'formula1' => '"AD,A,B,C"',
            'prompt_title' => 'Calificación literal',
            'prompt' => 'Elige AD, A, B o C.',
        ];
    } elseif ($criterio === 'estudiantes') {
        $validations[] = ['sqref' => "E2:E{$maxValidationRow}", 'formula1' => '"Masculino,Femenino"'];
        $validations[] = ['sqref' => "H2:H{$maxValidationRow}", 'formula1' => '"Activo,Retirado,Trasladado,Promoción,Promovido,Repitente,Recuperación"'];
    } elseif ($criterio === 'matriculas') {
        $validations[] = ['sqref' => "E2:E{$maxValidationRow}", 'formula1' => '"Masculino,Femenino"'];
        $validations[] = ['sqref' => "K2:K{$maxValidationRow}", 'formula1' => '"PADRE,MADRE,EMERGENCIA"'];
        $validations[] = ['sqref' => "AA2:AA{$maxValidationRow}", 'formula1' => '"Masculino,Femenino"'];
    } elseif ($criterio === 'padres') {
        $validations[] = ['sqref' => "B2:B{$maxValidationRow}", 'formula1' => '"padre,madre,emergencia,otro"'];
        $validations[] = ['sqref' => "D2:D{$maxValidationRow}", 'formula1' => '"SI,NO"'];
        $validations[] = ['sqref' => "I2:I{$maxValidationRow}", 'formula1' => '"Masculino,Femenino"'];
    }

    $sheets = [
        [
            'name' => 'Datos',
            'headers' => $meta['headers'],
            'rows' => $rows,
            'text_columns' => $meta['text_columns'],
            'freeze_header' => true,
            'auto_filter' => true,
            'validations' => $validations,
        ],
        [
            'name' => 'Catalogos_Instrucciones',
            'headers' => ['CATEGORIA', 'VALORES_VALIDOS', 'OBSERVACION', 'LISTA_CURSOS_SUGERIDOS', 'LISTA_PERIODOS', 'LISTA_NIVELES', 'LISTA_GRADOS', 'LISTA_SECCIONES'],
            'rows' => $refRows,
            'freeze_header' => true,
            'auto_filter' => false,
        ],
    ];

    $suffix = $modo === 'con_datos' ? '_con_datos_' . $anioFiltro : '_plantilla';
    excel_descargar_libro($sheets, 'formato_' . $criterio . $suffix);
}

/**
 * Mapea una fila indexada al formato asociativo según cabeceras esperadas.
 */
function excel_mapear_fila(array $normalizedHeaders, array $rawRow): array
{
    $assoc = [];
    foreach ($normalizedHeaders as $idx => $key) {
        if ($key === '') {
            continue;
        }
        $assoc[$key] = trim((string) ($rawRow[$idx] ?? ''));
    }
    return $assoc;
}

/**
 * Analiza y valida las filas de un archivo Excel/CSV antes de guardar en BD.
 */
function excel_analizar_importacion(PDO $pdo, string $criterio, array $parsed): array
{
    $catalogos = excel_cargar_catalogos($pdo);
    $headersNorm = $parsed['normalized_headers'];
    $rows = $parsed['rows'];

    $aniosActivosMap = [];
    foreach ($catalogos['anios'] as $a) {
        if (!empty($a['activo'])) {
            $aniosActivosMap[(int) $a['anio']] = (int) $a['id'];
        }
    }

    $periodosMap = [];
    foreach ($catalogos['periodos'] as $p) {
        $periodosMap[excel_norm_texto($p['nombre'])] = $p;
    }

    $conceptosMap = [];
    foreach ($catalogos['conceptos'] as $cp) {
        $conceptosMap[excel_norm_texto($cp['descripcion'])] = $cp;
    }

    // Precargar estudiantes por DNI para evitar N+1 excesivos
    $studentsByDni = [];
    $stStmt = $pdo->query('SELECT id, dni, nombres, apellido_paterno, apellido_materno FROM estudiante');
    foreach ($stStmt->fetchAll() as $st) {
        $studentsByDni[$st['dni']] = $st;
    }

    $analyzed = [];
    $counts = ['valido' => 0, 'advertencia' => 0, 'error' => 0];

    foreach ($rows as $rowIdx => $rawRow) {
        $filaExcel = $rowIdx + 2;
        $row = excel_mapear_fila($headersNorm, $rawRow);
        $entry = [
            'fila' => $filaExcel,
            'estado' => 'error',
            'resumen' => '',
            'mensaje' => '',
            'data' => null,
        ];

        if ($criterio === 'matriculas') {
            $dni = trim($row['dni_estudiante'] ?? $row['dni'] ?? '');
            $nombres = excel_upper($row['nombres'] ?? '');
            $ap = excel_upper($row['apellido_paterno'] ?? '');
            $am = excel_upper($row['apellido_materno'] ?? '');
            $sexoRaw = trim((string) ($row['sexo'] ?? ''));
            $sexoEst = normalizar_sexo($sexoRaw);
            $correoEst = strtolower(trim((string) ($row['correo_estudiante'] ?? $row['correo'] ?? '')));
            $anio = (int) ($row['anio'] ?? 0);
            $nivel = trim($row['nivel'] ?? '');
            $grado = trim($row['grado'] ?? '');
            $seccion = trim($row['seccion'] ?? '');
            $apoderadoTipo = strtolower(trim($row['apoderado_principal'] ?? ''));

            $existingStudent = $studentsByDni[$dni] ?? null;
            if ($existingStudent) {
                $nombres = $nombres !== '' ? $nombres : $existingStudent['nombres'];
                $ap = $ap !== '' ? $ap : $existingStudent['apellido_paterno'];
                $am = $am !== '' ? $am : $existingStudent['apellido_materno'];
            }
            $entry['resumen'] = ($dni ?: 'Sin DNI') . ' - ' . trim("$ap $am, $nombres") . " ({$anio} {$nivel} {$grado} {$seccion})";

            $aula = excel_resolver_aula($catalogos['aulas'], $nivel, $grado, $seccion);
            $yearId = $aniosActivosMap[$anio] ?? null;

            if (!preg_match('/^\d{8}$/', $dni)) {
                $entry['mensaje'] = 'El DNI del estudiante debe tener 8 dígitos.';
            } elseif (!$existingStudent && ($nombres === '' || $ap === '' || $am === '')) {
                $entry['mensaje'] = 'Para estudiante nuevo, completa nombres, apellido paterno y materno.';
            } elseif (!es_sexo_valido_o_vacio($sexoRaw)) {
                $entry['mensaje'] = 'El campo sexo del estudiante debe ser Masculino o Femenino.';
            } elseif ($correoEst !== '' && (!filter_var($correoEst, FILTER_VALIDATE_EMAIL) || strlen($correoEst) > 120)) {
                $entry['mensaje'] = 'El correo institucional del estudiante no es válido.';
            } elseif ($yearId === null) {
                $entry['mensaje'] = "El año {$anio} no existe o no está activo.";
            } elseif (!$aula) {
                $entry['mensaje'] = "No se encontró el aula {$nivel} / {$grado} / {$seccion} activa.";
            } else {
                // Verificar si ya tiene matrícula ese año
                $yaMatriculado = false;
                if ($existingStudent) {
                    $chk = $pdo->prepare('SELECT 1 FROM matricula WHERE estudiante_id = :eid AND anio_id = :aid');
                    $chk->execute(['eid' => $existingStudent['id'], 'aid' => $yearId]);
                    $yaMatriculado = (bool) $chk->fetchColumn();
                }

                if ($yaMatriculado) {
                    $entry['estado'] = 'advertencia';
                    $entry['mensaje'] = "Ya cuenta con matrícula en el año {$anio} (se omitirá).";
                } else {
                    // Validar contactos familiares
                    $contacts = [];
                    $contactErr = '';
                    foreach ([
                        'padre' => ['label' => 'Padre', 'extra' => []],
                        'madre' => ['label' => 'Madre', 'extra' => []],
                        'emergencia' => ['label' => 'Emergencia', 'extra' => ['parentesco', 'celular']],
                    ] as $prefix => $cfg) {
                        $cDni = trim($row[$prefix . '_dni'] ?? '');
                        $cNom = excel_upper($row[$prefix . '_nombres'] ?? '');
                        $cAp = excel_upper($row[$prefix . '_apellido_paterno'] ?? '');
                        $cAm = excel_upper($row[$prefix . '_apellido_materno'] ?? '');
                        $cCel = trim($row[$prefix . '_celular'] ?? '');
                        $cPar = excel_upper($row[$prefix . '_parentesco'] ?? ($prefix === 'padre' ? 'PADRE' : ($prefix === 'madre' ? 'MADRE' : '')));
                        $cSexoRaw = trim((string) ($row[$prefix . '_sexo'] ?? ''));
                        $cSexo = match ($prefix) {
                            'padre' => 'Masculino',
                            'madre' => 'Femenino',
                            default => normalizar_sexo($cSexoRaw),
                        };

                        $hasAny = ($cDni !== '' || $cNom !== '' || $cAp !== '' || $cAm !== '' || $cCel !== '');
                        if (!$hasAny) {
                            continue;
                        }
                        if ($prefix === 'emergencia' && !es_sexo_valido_o_vacio($cSexoRaw)) {
                            $contactErr = 'Emergencia: el sexo debe ser Masculino o Femenino.';
                            break;
                        }
                        if (!preg_match('/^\d{8}$/', $cDni)) {
                            $contactErr = "{$cfg['label']}: el DNI debe tener 8 dígitos.";
                            break;
                        }
                        if ($cNom === '' || $cAp === '') {
                            $contactErr = "{$cfg['label']}: completa nombres y apellido paterno.";
                            break;
                        }
                        if ($prefix === 'emergencia' && ($cPar === '' || $cCel === '')) {
                            $contactErr = 'Emergencia: completa parentesco y celular.';
                            break;
                        }
                        if ($cCel !== '' && !preg_match('/^\d{9}$/', $cCel)) {
                            $contactErr = "{$cfg['label']}: el celular debe tener 9 dígitos.";
                            break;
                        }
                        $contacts[$prefix] = [
                            'dni' => $cDni, 'nombres' => $cNom, 'apellido_paterno' => $cAp,
                            'apellido_materno' => $cAm, 'sexo' => $cSexo, 'celular' => $cCel, 'parentesco' => $cPar,
                        ];
                    }

                    if ($contactErr !== '') {
                        $entry['mensaje'] = $contactErr;
                    } else {
                        // Determinar apoderado principal
                        if ($apoderadoTipo === '' && count($contacts) === 1) {
                            $apoderadoTipo = (string) array_key_first($contacts);
                        }
                        $existingPrimaryId = null;
                        if ($existingStudent && empty($contacts)) {
                            $pStmt = $pdo->prepare(
                                'SELECT responsable_id FROM estudiante_responsable
                                 WHERE estudiante_id = :eid
                                 ORDER BY es_apoderado DESC, CASE tipo WHEN \'padre\' THEN 1 WHEN \'madre\' THEN 2 ELSE 3 END
                                 LIMIT 1'
                            );
                            $pStmt->execute(['eid' => $existingStudent['id']]);
                            $existingPrimaryId = $pStmt->fetchColumn() ?: null;
                        }

                        if (!empty($contacts) && (!in_array($apoderadoTipo, ['padre', 'madre', 'emergencia'], true) || !isset($contacts[$apoderadoTipo]))) {
                            $entry['mensaje'] = 'Indica un apoderado_principal válido (PADRE, MADRE o EMERGENCIA) con datos completos.';
                        } elseif (empty($contacts) && !$existingPrimaryId) {
                            $entry['mensaje'] = 'Registra al menos un padre, madre o contacto de emergencia.';
                        } else {
                            $entry['estado'] = 'valido';
                            $entry['mensaje'] = $existingStudent ? 'Listo para matricular (estudiante existente).' : 'Listo para crear estudiante y matricular.';
                            $entry['data'] = [
                                'existing_student_id' => $existingStudent ? (int) $existingStudent['id'] : null,
                                'dni' => $dni,
                                'nombres' => $nombres,
                                'apellido_paterno' => $ap,
                                'apellido_materno' => $am,
                                'sexo' => $sexoEst,
                                'correo' => $correoEst !== '' ? $correoEst : null,
                                'anio_id' => $yearId,
                                'anio' => $anio,
                                'nivel_id' => (int) $aula['nivel_id'],
                                'grado_seccion_id' => (int) $aula['grado_seccion_id'],
                                'apoderado_tipo' => $apoderadoTipo,
                                'contacts' => $contacts,
                                'existing_primary_id' => $existingPrimaryId ? (int) $existingPrimaryId : null,
                            ];
                        }
                    }
                }
            }
        } elseif ($criterio === 'estudiantes') {
            $dni = trim($row['dni'] ?? '');
            $nombres = excel_upper($row['nombres'] ?? '');
            $ap = excel_upper($row['apellido_paterno'] ?? '');
            $am = excel_upper($row['apellido_materno'] ?? '');
            $sexoRaw = trim((string) ($row['sexo'] ?? ''));
            $sexoEst = normalizar_sexo($sexoRaw);
            $correoEst = strtolower(trim((string) ($row['correo_institucional'] ?? $row['correo_estudiante'] ?? $row['correo'] ?? '')));
            $fnacRaw = trim($row['fecha_nacimiento'] ?? '');
            $fnac = $fnacRaw === '' ? null : excel_normalizar_fecha($fnacRaw);
            $estadoRaw = trim($row['estado_academico'] ?? 'Activo');
            $validStates = ['Activo', 'Retirado', 'Trasladado', 'Promoción', 'Promovido', 'Repitente', 'Recuperación'];
            $matchedState = null;
            foreach ($validStates as $stOption) {
                if (excel_norm_texto($stOption) === excel_norm_texto($estadoRaw)) {
                    $matchedState = $stOption;
                    break;
                }
            }

            $entry['resumen'] = ($dni ?: 'Sin DNI') . ' - ' . trim("$ap $am, $nombres");
            if (!preg_match('/^\d{8}$/', $dni)) {
                $entry['mensaje'] = 'El DNI debe tener 8 dígitos.';
            } elseif ($nombres === '' || $ap === '' || $am === '') {
                $entry['mensaje'] = 'Completa nombres, apellido paterno y apellido materno.';
            } elseif (!es_sexo_valido_o_vacio($sexoRaw)) {
                $entry['mensaje'] = 'El campo sexo debe ser Masculino o Femenino.';
            } elseif ($correoEst !== '' && (!filter_var($correoEst, FILTER_VALIDATE_EMAIL) || strlen($correoEst) > 120)) {
                $entry['mensaje'] = 'El correo institucional no es válido.';
            } elseif ($fnacRaw !== '' && $fnac === null) {
                $entry['mensaje'] = 'Fecha de nacimiento inválida (usa YYYY-MM-DD o DD/MM/YYYY).';
            } elseif ($matchedState === null) {
                $entry['mensaje'] = 'Estado académico no válido.';
            } else {
                $entry['estado'] = 'valido';
                $entry['mensaje'] = isset($studentsByDni[$dni]) ? 'Actualizará datos del estudiante existente.' : 'Registrará estudiante nuevo.';
                $entry['data'] = [
                    'dni' => $dni,
                    'nombres' => $nombres,
                    'apellido_paterno' => $ap,
                    'apellido_materno' => $am,
                    'sexo' => $sexoEst,
                    'correo' => $correoEst !== '' ? $correoEst : null,
                    'fecha_nacimiento' => $fnac,
                    'estado_academico' => $matchedState,
                ];
            }
        } elseif ($criterio === 'padres') {
            $estDni = trim($row['dni_estudiante'] ?? '');
            $tipo = strtolower(trim($row['tipo'] ?? ''));
            $parentesco = excel_upper($row['parentesco'] ?? '');
            $esApod = in_array(excel_norm_texto($row['es_apoderado'] ?? 'no'), ['si', '1', 'true', 'x', 'yes'], true);
            $respDni = trim($row['dni_responsable'] ?? $row['dni'] ?? '');
            $nombres = excel_upper($row['nombres'] ?? '');
            $ap = excel_upper($row['apellido_paterno'] ?? '');
            $am = excel_upper($row['apellido_materno'] ?? '');
            $sexoRaw = trim((string) ($row['sexo'] ?? ''));
            $sexoResp = match ($tipo) {
                'padre' => normalizar_sexo($sexoRaw) ?? 'Masculino',
                'madre' => normalizar_sexo($sexoRaw) ?? 'Femenino',
                default => normalizar_sexo($sexoRaw),
            };
            $celular = trim($row['celular'] ?? '');
            $direccion = trim($row['direccion'] ?? '');
            $correo = strtolower(trim((string) ($row['correo'] ?? '')));
            $tarjeta = trim($row['nro_tarjeta_apafa'] ?? '');
            $cuotaRaw = trim($row['cuota_apafa'] ?? '');
            $cuota = $cuotaRaw === '' ? 0.0 : (is_numeric($cuotaRaw) ? round((float) $cuotaRaw, 2) : -1);

            $student = $studentsByDni[$estDni] ?? null;
            $entry['resumen'] = "Est. {$estDni} ← {$respDni} (" . trim("$ap $am, $nombres") . ')';

            if (!preg_match('/^\d{8}$/', $estDni) || !$student) {
                $entry['mensaje'] = "No existe estudiante registrado con DNI {$estDni}.";
            } elseif (!in_array($tipo, ['padre', 'madre', 'emergencia', 'otro'], true)) {
                $entry['mensaje'] = 'El campo tipo debe ser: padre, madre, emergencia u otro.';
            } elseif (!preg_match('/^\d{8}$/', $respDni)) {
                $entry['mensaje'] = 'El DNI del responsable debe tener 8 dígitos.';
            } elseif ($nombres === '' || $ap === '') {
                $entry['mensaje'] = 'Completa nombres y apellido paterno del responsable.';
            } elseif (!es_sexo_valido_o_vacio($sexoRaw)) {
                $entry['mensaje'] = 'El campo sexo del responsable debe ser Masculino o Femenino.';
            } elseif ($celular !== '' && !preg_match('/^\d{9}$/', $celular)) {
                $entry['mensaje'] = 'El celular debe tener 9 dígitos.';
            } elseif ($correo !== '' && (!filter_var($correo, FILTER_VALIDATE_EMAIL) || strlen($correo) > 120)) {
                $entry['mensaje'] = 'El correo del responsable no es válido.';
            } elseif ($cuota < 0) {
                $entry['mensaje'] = 'La cuota APAFA debe ser un monto válido.';
            } else {
                if ($parentesco === '') {
                    $parentesco = match ($tipo) {
                        'padre' => 'PADRE',
                        'madre' => 'MADRE',
                        default => 'APODERADO',
                    };
                }
                $entry['estado'] = 'valido';
                $entry['mensaje'] = 'Listo para vincular/actualizar responsable.';
                $entry['data'] = [
                    'estudiante_id' => (int) $student['id'],
                    'tipo' => $tipo,
                    'parentesco' => $parentesco,
                    'es_apoderado' => $esApod,
                    'dni' => $respDni,
                    'nombres' => $nombres,
                    'apellido_paterno' => $ap,
                    'apellido_materno' => $am,
                    'sexo' => $sexoResp,
                    'celular' => $celular,
                    'direccion' => $direccion,
                    'correo' => $correo,
                    'nro_tarjeta_apafa' => $tarjeta !== '' ? $tarjeta : null,
                    'cuota_apafa' => $cuota,
                ];
            }
        } elseif ($criterio === 'calificaciones') {
            $anio = (int) ($row['anio'] ?? 0);
            $nivel = trim($row['nivel'] ?? '');
            $grado = trim($row['grado'] ?? '');
            $seccion = trim($row['seccion'] ?? '');
            $cursoNombre = trim($row['curso'] ?? '');
            $periodoNombre = trim($row['periodo'] ?? '');
            $dni = trim($row['dni_estudiante'] ?? '');
            $nota = strtoupper(trim($row['nota'] ?? ''));
            $obs = trim($row['observacion'] ?? '');

            $entry['resumen'] = "{$dni} · {$cursoNombre} ({$periodoNombre}) → {$nota}";
            $yearId = $aniosActivosMap[$anio] ?? null;
            $aula = excel_resolver_aula($catalogos['aulas'], $nivel, $grado, $seccion);
            $periodo = $periodosMap[excel_norm_texto($periodoNombre)] ?? null;
            $student = $studentsByDni[$dni] ?? null;

            if ($nota === '') {
                $entry['estado'] = 'advertencia';
                $entry['mensaje'] = 'Nota vacía (se omitirá esta fila).';
            } elseif (!in_array($nota, ['AD', 'A', 'B', 'C'], true)) {
                $entry['mensaje'] = 'La nota debe ser AD, A, B o C.';
            } elseif (!$student) {
                $entry['mensaje'] = "No existe estudiante con DNI {$dni}.";
            } elseif (!$yearId || !$aula) {
                $entry['mensaje'] = 'Año, nivel, grado o sección inválidos o inactivos.';
            } elseif (!$periodo) {
                $entry['mensaje'] = "Periodo académico '{$periodoNombre}' no encontrado.";
            } else {
                // Buscar curso que corresponda al grado
                $cursoMatch = null;
                $cursoNorm = excel_norm_texto($cursoNombre);
                $aulaCursoPref = excel_norm_texto($aula['nivel_nombre'] . ' - ' . $aula['grado_nombre']);
                $aulaGradoNorm = excel_norm_texto($aula['grado_nombre']);
                foreach ($catalogos['cursos'] as $c) {
                    if (excel_norm_texto($c['nombre']) !== $cursoNorm) {
                        continue;
                    }
                    $cGradoNorm = excel_norm_texto($c['grado']);
                    if ($cGradoNorm === $aulaCursoPref || $cGradoNorm === $aulaGradoNorm) {
                        $cursoMatch = $c;
                        break;
                    }
                }
                if (!$cursoMatch) {
                    $entry['mensaje'] = "Curso '{$cursoNombre}' no está asignado a {$aula['nivel_nombre']} - {$aula['grado_nombre']}.";
                } elseif (strtolower((string) ($_SESSION['rol'] ?? '')) === 'profesor'
                    && (int) ($cursoMatch['profesor_id'] ?? 0) !== (int) ($_SESSION['user_id'] ?? 0)) {
                    $entry['mensaje'] = "No tienes asignado el curso '{$cursoMatch['nombre']}' para registrar notas.";
                } else {
                    $matStmt = $pdo->prepare(
                        'SELECT id FROM matricula
                         WHERE estudiante_id = :eid AND anio_id = :aid AND grado_seccion_id = :gsid
                         LIMIT 1'
                    );
                    $matStmt->execute([
                        'eid' => $student['id'],
                        'aid' => $yearId,
                        'gsid' => $aula['grado_seccion_id'],
                    ]);
                    $matriculaId = $matStmt->fetchColumn();
                    if (!$matriculaId) {
                        $entry['mensaje'] = "El estudiante {$dni} no está matriculado en {$aula['nivel_nombre']} {$aula['grado_nombre']} \"{$aula['seccion_nombre']}\" ({$anio}).";
                    } else {
                        $entry['estado'] = 'valido';
                        $entry['mensaje'] = "Listo para registrar nota {$nota}.";
                        $entry['data'] = [
                            'matricula_id' => (int) $matriculaId,
                            'curso_id' => (int) $cursoMatch['id'],
                            'periodo_id' => (int) $periodo['id'],
                            'nota' => $nota,
                            'observacion' => mb_substr($obs, 0, 250, 'UTF-8'),
                        ];
                    }
                }
            }
        } elseif ($criterio === 'pagos') {
            $anio = (int) ($row['anio'] ?? date('Y'));
            $dni = trim($row['dni_estudiante'] ?? '');
            $conceptoNombre = trim($row['concepto'] ?? '');
            $montoTotalRaw = trim($row['monto_total'] ?? '');
            $abonoRaw = trim($row['abono'] ?? '');
            $fechaRaw = trim($row['fecha_pago'] ?? date('Y-m-d'));
            $fecha = excel_normalizar_fecha($fechaRaw);
            $nroRecibo = mb_substr(trim($row['nro_recibo'] ?? ''), 0, 30, 'UTF-8');
            $talonario = mb_substr(trim($row['talonario'] ?? ''), 0, 30, 'UTF-8');
            $entregadoPor = mb_substr(trim($row['entregado_por'] ?? ''), 0, 150, 'UTF-8');
            $observacion = mb_substr(trim($row['observacion'] ?? ''), 0, 250, 'UTF-8');

            $entry['resumen'] = "{$dni} · {$conceptoNombre} · S/ {$abonoRaw}";
            $student = $studentsByDni[$dni] ?? null;
            $yearId = $aniosActivosMap[$anio] ?? null;
            $concepto = $conceptosMap[excel_norm_texto($conceptoNombre)] ?? null;

            if ($abonoRaw === '' || (is_numeric($abonoRaw) && (float) $abonoRaw == 0.0)) {
                $entry['estado'] = 'advertencia';
                $entry['mensaje'] = 'Sin abono ingresado (se omitirá esta fila).';
            } elseif (!$student) {
                $entry['mensaje'] = "No existe estudiante con DNI {$dni}.";
            } elseif (!$yearId) {
                $entry['mensaje'] = "Año {$anio} no válido o inactivo.";
            } elseif (!$concepto) {
                $entry['mensaje'] = "Concepto '{$conceptoNombre}' no encontrado o inactivo.";
            } elseif (!is_numeric($abonoRaw) || (float) $abonoRaw <= 0) {
                $entry['mensaje'] = 'El monto de abono debe ser mayor a 0.';
            } elseif ($fecha === null) {
                $entry['mensaje'] = 'Fecha de pago inválida (usa YYYY-MM-DD o DD/MM/YYYY).';
            } else {
                $matStmt = $pdo->prepare(
                    "SELECT m.id,
                            COALESCE(
                                m.apoderado_principal_id,
                                (SELECT responsable_id FROM estudiante_responsable
                                 WHERE estudiante_id = m.estudiante_id
                                 ORDER BY es_apoderado DESC, id
                                 LIMIT 1)
                            ) AS apoderado_id,
                            CONCAT_WS(' ', r.nombres, r.apellido_paterno, r.apellido_materno) AS apoderado_nombre
                     FROM matricula m
                     LEFT JOIN responsable r ON r.id = COALESCE(
                         m.apoderado_principal_id,
                         (SELECT responsable_id FROM estudiante_responsable
                          WHERE estudiante_id = m.estudiante_id
                          ORDER BY es_apoderado DESC, id
                          LIMIT 1)
                     )
                     WHERE m.estudiante_id = :eid AND m.anio_id = :aid AND m.estado = 'Activa'
                     LIMIT 1"
                );
                $matStmt->execute(['eid' => $student['id'], 'aid' => $yearId]);
                $mat = $matStmt->fetch();

                $totalTarifa = $concepto['monto_default'] !== null ? (float) $concepto['monto_default'] : (is_numeric($montoTotalRaw) ? (float) $montoTotalRaw : 0.0);
                if (!$mat) {
                    $entry['mensaje'] = "El estudiante {$dni} no tiene matrícula activa en {$anio}.";
                } elseif (!$mat['apoderado_id']) {
                    $entry['mensaje'] = "El estudiante {$dni} no tiene apoderado principal asignado.";
                } elseif ($totalTarifa <= 0) {
                    $entry['mensaje'] = 'Especifica un monto_total mayor a 0 para este concepto variable.';
                } else {
                    if ($entregadoPor === '') {
                        $entregadoPor = $mat['apoderado_nombre'] ?: 'APODERADO';
                    }
                    $entry['estado'] = 'valido';
                    $entry['mensaje'] = 'Listo para registrar en Caja.';
                    $entry['data'] = [
                        'matricula_id' => (int) $mat['id'],
                        'apoderado_id' => (int) $mat['apoderado_id'],
                        'apoderado_nombre' => $mat['apoderado_nombre'] ?: 'APODERADO',
                        'concepto_id' => (int) $concepto['id'],
                        'concepto_desc' => $concepto['descripcion'],
                        'tipo_cobro' => $concepto['tipo_cobro'],
                        'monto_total' => round($totalTarifa, 2),
                        'abono' => round((float) $abonoRaw, 2),
                        'fecha_pago' => $fecha,
                        'nro_recibo' => $nroRecibo !== '' ? $nroRecibo : null,
                        'talonario' => $talonario !== '' ? $talonario : null,
                        'entregado_por' => $entregadoPor,
                        'observacion' => $observacion,
                    ];
                }
            }
        }

        $counts[$entry['estado']]++;
        $analyzed[] = $entry;
    }

    return [
        'rows' => $analyzed,
        'counts' => $counts,
    ];
}

/**
 * Persiste únicamente las filas válidas analizadas dentro de una transacción segura.
 *
 * @return array{importados: int, omitidos: int, errores: string[]}
 */
function excel_ejecutar_importacion(PDO $pdo, string $criterio, array $analyzedRows): array
{
    $importados = 0;
    $omitidos = 0;
    $errores = [];

    $pdo->beginTransaction();
    try {
        foreach ($analyzedRows as $idx => $item) {
            if (($item['estado'] ?? '') !== 'valido' || empty($item['data'])) {
                $omitidos++;
                continue;
            }
            $data = $item['data'];
            $savepoint = 'sp_row_' . $idx;
            $pdo->exec('SAVEPOINT ' . $savepoint);

            try {
                $esPg = db_is_pgsql($pdo);
                if ($criterio === 'matriculas') {
                    $studentId = $data['existing_student_id'];
                    if (!$studentId) {
                        $sqlEstMat = $esPg
                            ? "INSERT INTO estudiante (dni, nombres, apellido_paterno, apellido_materno, sexo, correo)
                               VALUES (:dni, :nombres, :ap, :am, :sexo, :correo)
                               ON CONFLICT (dni) DO UPDATE SET
                                   nombres = EXCLUDED.nombres,
                                   apellido_paterno = EXCLUDED.apellido_paterno,
                                   apellido_materno = EXCLUDED.apellido_materno,
                                   sexo = COALESCE(EXCLUDED.sexo, estudiante.sexo),
                                   correo = COALESCE(NULLIF(EXCLUDED.correo, ''), estudiante.correo)
                               RETURNING id"
                            : 'INSERT INTO estudiante (dni, nombres, apellido_paterno, apellido_materno, sexo, correo)
                               VALUES (:dni, :nombres, :ap, :am, :sexo, :correo)
                               ON DUPLICATE KEY UPDATE
                                  id = LAST_INSERT_ID(id),
                                  nombres = VALUES(nombres),
                                  apellido_paterno = VALUES(apellido_paterno),
                                  apellido_materno = VALUES(apellido_materno),
                                  sexo = COALESCE(VALUES(sexo), sexo),
                                  correo = COALESCE(NULLIF(VALUES(correo), \'\'), correo)';
                        $stStmt = $pdo->prepare($sqlEstMat);
                        $stStmt->execute([
                            'dni' => $data['dni'],
                            'nombres' => $data['nombres'],
                            'ap' => $data['apellido_paterno'],
                            'am' => $data['apellido_materno'],
                            'sexo' => $data['sexo'],
                            'correo' => $data['correo'],
                        ]);
                        $studentId = $esPg ? (int) $stStmt->fetchColumn() : (int) $pdo->lastInsertId();
                    } elseif ($data['sexo'] !== null || $data['correo'] !== null) {
                        $pdo->prepare(
                            'UPDATE estudiante
                             SET sexo = COALESCE(:sexo, sexo),
                                 correo = COALESCE(:correo, correo),
                                 actualizado_en = CURRENT_TIMESTAMP
                             WHERE id = :id'
                        )->execute([
                            'sexo' => $data['sexo'],
                            'correo' => $data['correo'],
                            'id' => $studentId,
                        ]);
                    }

                    $primaryId = $data['existing_primary_id'];
                    if (!empty($data['contacts'])) {
                        $pdo->prepare('UPDATE estudiante_responsable SET es_apoderado = FALSE WHERE estudiante_id = :eid')
                            ->execute(['eid' => $studentId]);

                        foreach ($data['contacts'] as $tipo => $c) {
                            $sqlRespUp = $esPg
                                ? "INSERT INTO responsable (dni, nombres, apellido_paterno, apellido_materno, sexo, celular)
                                   VALUES (:dni, :nombres, :ap, :am, :sexo, :cel)
                                   ON CONFLICT (dni) DO UPDATE SET
                                      nombres = EXCLUDED.nombres,
                                      apellido_paterno = EXCLUDED.apellido_paterno,
                                      apellido_materno = EXCLUDED.apellido_materno,
                                      sexo = COALESCE(EXCLUDED.sexo, responsable.sexo),
                                      celular = COALESCE(NULLIF(EXCLUDED.celular, ''), responsable.celular)
                                   RETURNING id"
                                : "INSERT INTO responsable (dni, nombres, apellido_paterno, apellido_materno, sexo, celular)
                                   VALUES (:dni, :nombres, :ap, :am, :sexo, :cel)
                                   ON DUPLICATE KEY UPDATE
                                      id = LAST_INSERT_ID(id),
                                      nombres = VALUES(nombres),
                                      apellido_paterno = VALUES(apellido_paterno),
                                      apellido_materno = VALUES(apellido_materno),
                                      sexo = COALESCE(VALUES(sexo), sexo),
                                      celular = COALESCE(NULLIF(VALUES(celular), ''), celular)";
                            $rStmt = $pdo->prepare($sqlRespUp);
                            $rStmt->execute([
                                'dni' => $c['dni'],
                                'nombres' => $c['nombres'],
                                'ap' => $c['apellido_paterno'],
                                'am' => $c['apellido_materno'],
                                'sexo' => $c['sexo'] ?? null,
                                'cel' => $c['celular'],
                            ]);
                            $respId = $esPg ? (int) $rStmt->fetchColumn() : (int) $pdo->lastInsertId();
                            $isPrimary = ($tipo === $data['apoderado_tipo']);
                            $sqlErUp = $esPg
                                ? 'INSERT INTO estudiante_responsable (estudiante_id, responsable_id, parentesco, tipo, es_apoderado)
                                   VALUES (:eid, :rid, :par, :tipo, :es_apod)
                                   ON CONFLICT (estudiante_id, responsable_id) DO UPDATE SET
                                      parentesco = EXCLUDED.parentesco,
                                      tipo = EXCLUDED.tipo,
                                      es_apoderado = EXCLUDED.es_apoderado'
                                : 'INSERT INTO estudiante_responsable (estudiante_id, responsable_id, parentesco, tipo, es_apoderado)
                                   VALUES (:eid, :rid, :par, :tipo, :es_apod)
                                   ON DUPLICATE KEY UPDATE
                                      parentesco = VALUES(parentesco),
                                      tipo = VALUES(tipo),
                                      es_apoderado = VALUES(es_apoderado)';
                            $erStmt = $pdo->prepare($sqlErUp);
                            $erStmt->execute([
                                'eid' => $studentId,
                                'rid' => $respId,
                                'par' => $c['parentesco'] ?: 'APODERADO',
                                'tipo' => $tipo,
                                'es_apod' => db_bool($pdo, $isPrimary),
                            ]);
                            if ($isPrimary) {
                                $primaryId = $respId;
                            }
                        }
                    }

                    $mStmt = $pdo->prepare(
                        'INSERT INTO matricula (estudiante_id, anio_id, nivel_id, grado_seccion_id, apoderado_principal_id, registrado_por)
                         VALUES (:eid, :aid, :nid, :gsid, :apid, :reg)'
                    );
                    $mStmt->execute([
                        'eid' => $studentId,
                        'aid' => $data['anio_id'],
                        'nid' => $data['nivel_id'],
                        'gsid' => $data['grado_seccion_id'],
                        'apid' => $primaryId,
                        'reg' => $_SESSION['user_id'] ?? null,
                    ]);
                } elseif ($criterio === 'estudiantes') {
                    $sqlEstUp = $esPg
                        ? "INSERT INTO estudiante (dni, nombres, apellido_paterno, apellido_materno, sexo, correo, fecha_nacimiento, estado_academico)
                           VALUES (:dni, :nombres, :ap, :am, :sexo, :correo, :fnac, :estado)
                           ON CONFLICT (dni) DO UPDATE SET
                              nombres = EXCLUDED.nombres,
                              apellido_paterno = EXCLUDED.apellido_paterno,
                              apellido_materno = EXCLUDED.apellido_materno,
                              sexo = COALESCE(EXCLUDED.sexo, estudiante.sexo),
                              correo = COALESCE(NULLIF(EXCLUDED.correo, ''), estudiante.correo),
                              fecha_nacimiento = COALESCE(EXCLUDED.fecha_nacimiento, estudiante.fecha_nacimiento),
                              estado_academico = EXCLUDED.estado_academico,
                              actualizado_en = CURRENT_TIMESTAMP"
                        : 'INSERT INTO estudiante (dni, nombres, apellido_paterno, apellido_materno, sexo, correo, fecha_nacimiento, estado_academico)
                           VALUES (:dni, :nombres, :ap, :am, :sexo, :correo, :fnac, :estado)
                           ON DUPLICATE KEY UPDATE
                              nombres = VALUES(nombres),
                              apellido_paterno = VALUES(apellido_paterno),
                              apellido_materno = VALUES(apellido_materno),
                              sexo = COALESCE(VALUES(sexo), sexo),
                              correo = COALESCE(NULLIF(VALUES(correo), \'\'), correo),
                              fecha_nacimiento = COALESCE(VALUES(fecha_nacimiento), fecha_nacimiento),
                              estado_academico = VALUES(estado_academico),
                              actualizado_en = CURRENT_TIMESTAMP';
                    $stStmt = $pdo->prepare($sqlEstUp);
                    $stStmt->execute([
                        'dni' => $data['dni'],
                        'nombres' => $data['nombres'],
                        'ap' => $data['apellido_paterno'],
                        'am' => $data['apellido_materno'],
                        'sexo' => $data['sexo'],
                        'correo' => $data['correo'],
                        'fnac' => $data['fecha_nacimiento'],
                        'estado' => $data['estado_academico'],
                    ]);
                } elseif ($criterio === 'padres') {
                    $sqlPadreUp = $esPg
                        ? "INSERT INTO responsable (dni, nombres, apellido_paterno, apellido_materno, sexo, celular, direccion, correo, nro_tarjeta_apafa, cuota_apafa)
                           VALUES (:dni, :nombres, :ap, :am, :sexo, :cel, :dir, :correo, :tarjeta, :cuota)
                           ON CONFLICT (dni) DO UPDATE SET
                              nombres = EXCLUDED.nombres,
                              apellido_paterno = EXCLUDED.apellido_paterno,
                              apellido_materno = EXCLUDED.apellido_materno,
                              sexo = COALESCE(EXCLUDED.sexo, responsable.sexo),
                              celular = COALESCE(NULLIF(EXCLUDED.celular, ''), responsable.celular),
                              direccion = COALESCE(NULLIF(EXCLUDED.direccion, ''), responsable.direccion),
                              correo = COALESCE(NULLIF(EXCLUDED.correo, ''), responsable.correo),
                              nro_tarjeta_apafa = COALESCE(EXCLUDED.nro_tarjeta_apafa, responsable.nro_tarjeta_apafa),
                              cuota_apafa = CASE WHEN EXCLUDED.cuota_apafa > 0 THEN EXCLUDED.cuota_apafa ELSE responsable.cuota_apafa END
                           RETURNING id"
                        : "INSERT INTO responsable (dni, nombres, apellido_paterno, apellido_materno, sexo, celular, direccion, correo, nro_tarjeta_apafa, cuota_apafa)
                           VALUES (:dni, :nombres, :ap, :am, :sexo, :cel, :dir, :correo, :tarjeta, :cuota)
                           ON DUPLICATE KEY UPDATE
                              id = LAST_INSERT_ID(id),
                              nombres = VALUES(nombres),
                              apellido_paterno = VALUES(apellido_paterno),
                              apellido_materno = VALUES(apellido_materno),
                              sexo = COALESCE(VALUES(sexo), sexo),
                              celular = COALESCE(NULLIF(VALUES(celular), ''), celular),
                              direccion = COALESCE(NULLIF(VALUES(direccion), ''), direccion),
                              correo = COALESCE(NULLIF(VALUES(correo), ''), correo),
                              nro_tarjeta_apafa = COALESCE(VALUES(nro_tarjeta_apafa), nro_tarjeta_apafa),
                              cuota_apafa = CASE WHEN VALUES(cuota_apafa) > 0 THEN VALUES(cuota_apafa) ELSE cuota_apafa END";
                    $rStmt = $pdo->prepare($sqlPadreUp);
                    $rStmt->execute([
                        'dni' => $data['dni'],
                        'nombres' => $data['nombres'],
                        'ap' => $data['apellido_paterno'],
                        'am' => $data['apellido_materno'],
                        'sexo' => $data['sexo'],
                        'cel' => $data['celular'],
                        'dir' => $data['direccion'],
                        'correo' => $data['correo'],
                        'tarjeta' => $data['nro_tarjeta_apafa'],
                        'cuota' => $data['cuota_apafa'],
                    ]);
                    $respId = $esPg ? (int) $rStmt->fetchColumn() : (int) $pdo->lastInsertId();

                    if ($data['es_apoderado']) {
                        $pdo->prepare('UPDATE estudiante_responsable SET es_apoderado = FALSE WHERE estudiante_id = :eid')
                            ->execute(['eid' => $data['estudiante_id']]);
                    }
                    if (in_array($data['tipo'], ['padre', 'madre'], true)) {
                        $pdo->prepare('DELETE FROM estudiante_responsable WHERE estudiante_id = :eid AND tipo = :tipo AND responsable_id <> :rid')
                            ->execute(['eid' => $data['estudiante_id'], 'tipo' => $data['tipo'], 'rid' => $respId]);
                    }

                    $sqlErPadre = $esPg
                        ? 'INSERT INTO estudiante_responsable (estudiante_id, responsable_id, parentesco, tipo, es_apoderado)
                           VALUES (:eid, :rid, :par, :tipo, :es_apod)
                           ON CONFLICT (estudiante_id, responsable_id) DO UPDATE SET
                              parentesco = EXCLUDED.parentesco,
                              tipo = EXCLUDED.tipo,
                              es_apoderado = EXCLUDED.es_apoderado'
                        : 'INSERT INTO estudiante_responsable (estudiante_id, responsable_id, parentesco, tipo, es_apoderado)
                           VALUES (:eid, :rid, :par, :tipo, :es_apod)
                           ON DUPLICATE KEY UPDATE
                              parentesco = VALUES(parentesco),
                              tipo = VALUES(tipo),
                              es_apoderado = VALUES(es_apoderado)';
                    $erStmt = $pdo->prepare($sqlErPadre);
                    $erStmt->execute([
                        'eid' => $data['estudiante_id'],
                        'rid' => $respId,
                        'par' => $data['parentesco'],
                        'tipo' => $data['tipo'],
                        'es_apod' => db_bool($pdo, (bool) $data['es_apoderado']),
                    ]);
                } elseif ($criterio === 'calificaciones') {
                    $sqlCalUp = $esPg
                        ? 'INSERT INTO calificacion (matricula_id, curso_id, periodo_id, nota, observacion, actualizado_en)
                           VALUES (:mid, :cid, :pid, :nota, :obs, CURRENT_TIMESTAMP)
                           ON CONFLICT (matricula_id, curso_id, periodo_id) DO UPDATE SET
                              nota = EXCLUDED.nota,
                              observacion = EXCLUDED.observacion,
                              actualizado_en = CURRENT_TIMESTAMP'
                        : 'INSERT INTO calificacion (matricula_id, curso_id, periodo_id, nota, observacion, actualizado_en)
                           VALUES (:mid, :cid, :pid, :nota, :obs, CURRENT_TIMESTAMP)
                           ON DUPLICATE KEY UPDATE
                              nota = VALUES(nota),
                              observacion = VALUES(observacion),
                              actualizado_en = CURRENT_TIMESTAMP';
                    $cStmt = $pdo->prepare($sqlCalUp);
                    $cStmt->execute([
                        'mid' => $data['matricula_id'],
                        'cid' => $data['curso_id'],
                        'pid' => $data['periodo_id'],
                        'nota' => $data['nota'],
                        'obs' => $data['observacion'],
                    ]);
                } elseif ($criterio === 'pagos') {
                    $totalCents = (int) round($data['monto_total'] * 100);
                    $abonoCents = (int) round($data['abono'] * 100);
                    $totalStr = number_format($totalCents / 100, 2, '.', '');

                    $accStmt = $pdo->prepare('SELECT * FROM cuenta_pago WHERE matricula_id = :mid AND concepto_id = :cid FOR UPDATE');
                    $accStmt->execute(['mid' => $data['matricula_id'], 'cid' => $data['concepto_id']]);
                    $cuenta = $accStmt->fetch();

                    if (!$cuenta) {
                        $pdo->prepare(
                            'INSERT INTO cuenta_pago (matricula_id, responsable_id, concepto_id, monto_total, monto_pagado, saldo_restante)
                             VALUES (:mid, :rid, :cid, :total, 0, :saldo)'
                        )->execute([
                            'mid' => $data['matricula_id'],
                            'rid' => $data['apoderado_id'],
                            'cid' => $data['concepto_id'],
                            'total' => $totalStr,
                            'saldo' => $totalStr,
                        ]);
                        $accStmt->execute(['mid' => $data['matricula_id'], 'cid' => $data['concepto_id']]);
                        $cuenta = $accStmt->fetch();
                    }

                    $cuentaTotalCents = (int) round((float) $cuenta['monto_total'] * 100);
                    $cuentaPaidCents = (int) round((float) $cuenta['monto_pagado'] * 100);
                    $cuentaBalanceCents = (int) round((float) $cuenta['saldo_restante'] * 100);
                    if ($abonoCents > $cuentaBalanceCents) {
                        throw new DomainException('El abono supera el saldo pendiente de la cuenta.');
                    }

                    $newPaidCents = $cuentaPaidCents + $abonoCents;
                    $newBalanceCents = $cuentaBalanceCents - $abonoCents;
                    $newPaidStr = number_format($newPaidCents / 100, 2, '.', '');
                    $newBalanceStr = number_format($newBalanceCents / 100, 2, '.', '');
                    $abonoStr = number_format($abonoCents / 100, 2, '.', '');

                    $pdo->prepare('UPDATE cuenta_pago SET monto_pagado = :pagado, saldo_restante = :saldo, actualizado_en = CURRENT_TIMESTAMP WHERE id = :id')
                        ->execute(['pagado' => $newPaidStr, 'saldo' => $newBalanceStr, 'id' => $cuenta['id']]);

                    $pdo->prepare(
                        'INSERT INTO pago (matricula_id, responsable_id, concepto_id, cuenta_pago_id, responsable, concepto,
                                           monto, monto_total, monto_pagado, saldo_restante, abono_hoy, entregado_por,
                                           nro_recibo, talonario, fecha_pago, estado, estado_pago, observacion, registrado_por)
                         VALUES (:mid, :rid, :cid, :cpid, :resp, :conc,
                                 :monto, :mtotal, :mpagado, :saldo, :abono, :entregado,
                                 :recibo, :talonario, :fecha, :estado, :estado_pago, :obs, :reg)'
                    )->execute([
                        'mid' => $data['matricula_id'],
                        'rid' => $data['apoderado_id'],
                        'cid' => $data['concepto_id'],
                        'cpid' => $cuenta['id'],
                        'resp' => $data['apoderado_nombre'],
                        'conc' => $data['concepto_desc'],
                        'monto' => $abonoStr,
                        'mtotal' => number_format($cuentaTotalCents / 100, 2, '.', ''),
                        'mpagado' => $newPaidStr,
                        'saldo' => $newBalanceStr,
                        'abono' => $abonoStr,
                        'entregado' => $data['entregado_por'],
                        'recibo' => $data['nro_recibo'],
                        'talonario' => $data['talonario'],
                        'fecha' => $data['fecha_pago'],
                        'estado' => $newBalanceCents === 0 ? 'Pagado' : 'Deuda',
                        'estado_pago' => $newBalanceCents === 0 ? 'pagado' : 'pendiente',
                        'obs' => $data['observacion'],
                        'reg' => $_SESSION['user_id'] ?? null,
                    ]);
                }

                $pdo->exec('RELEASE SAVEPOINT ' . $savepoint);
                $importados++;
            } catch (Throwable $rowEx) {
                $pdo->exec('ROLLBACK TO SAVEPOINT ' . $savepoint);
                $omitidos++;
                $errores[] = 'Fila ' . ($item['fila'] ?? '?') . ': ' . $rowEx->getMessage();
            }
        }

        registrar_auditoria(
            'importar_excel_' . $criterio,
            "Importación masiva Excel ({$criterio}): {$importados} registro(s) importado(s), {$omitidos} omitido(s)."
        );
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    }

    return [
        'importados' => $importados,
        'omitidos' => $omitidos,
        'errores' => $errores,
    ];
}
