<?php
/**
 * Helper compartido para paginación y selector de registros por pantalla.
 */

if (!function_exists('obtener_por_pagina')) {
    /**
     * Obtiene y valida la cantidad de registros por página.
     * Por defecto muestra 10 registros y permite elegir entre 10, 15, 20, 25, 50 o 100.
     */
    function obtener_por_pagina(mixed $rawValue = null, int $default = 10, array $allowed = [10, 15, 20, 25, 50, 100]): int
    {
        $source = $rawValue ?? ($_GET['por_pagina'] ?? $default);
        $parsed = filter_var($source, FILTER_VALIDATE_INT);
        if ($parsed !== false && in_array($parsed, $allowed, true)) {
            return $parsed;
        }
        return $default;
    }
}

if (!function_exists('render_selector_por_pagina')) {
    /**
     * Renderiza el selector desplegable de registros por pantalla.
     */
    function render_selector_por_pagina(int $porPagina, string $formId = '', array $options = [10, 15, 20, 25, 50, 100]): string
    {
        $selectId = $formId !== '' ? 'por-pagina-' . preg_replace('/[^a-zA-Z0-9_-]/', '', $formId) : 'por-pagina-select';
        $formAttr = $formId !== '' ? ' form="' . htmlspecialchars($formId, ENT_QUOTES, 'UTF-8') . '"' : '';

        $html = '<div class="d-inline-flex align-items-center gap-2">';
        $html .= '<label class="small text-muted mb-0 text-nowrap" for="' . htmlspecialchars($selectId, ENT_QUOTES, 'UTF-8') . '">Mostrar</label>';
        $html .= '<select class="form-select form-select-sm w-auto js-per-page-select" id="' . htmlspecialchars($selectId, ENT_QUOTES, 'UTF-8') . '" name="por_pagina"' . $formAttr . ' aria-label="Registros por pantalla">';
        foreach ($options as $option) {
            $optInt = (int) $option;
            $selected = $optInt === $porPagina ? ' selected' : '';
            $html .= '<option value="' . $optInt . '"' . $selected . '>' . $optInt . '</option>';
        }
        $html .= '</select>';
        $html .= '<span class="small text-muted text-nowrap">registros</span>';
        $html .= '</div>';

        return $html;
    }
}

if (!function_exists('render_paginacion_footer')) {
    /**
     * Renderiza la barra inferior con el resumen de registros mostrados,
     * el selector de cantidad por pantalla y los enlaces de paginación.
     */
    function render_paginacion_footer(array $config): string
    {
        $total = max(0, (int) ($config['total'] ?? 0));
        $mostrados = max(0, (int) ($config['mostrados'] ?? 0));
        $paginaActual = max(1, (int) ($config['pagina'] ?? 1));
        $porPagina = max(1, (int) ($config['por_pagina'] ?? 10));
        $totalPaginas = max(1, (int) ($config['total_paginas'] ?? 1));
        $offset = max(0, (int) ($config['offset'] ?? 0));
        $baseUrl = (string) ($config['base_url'] ?? '');
        $queryParams = is_array($config['query_params'] ?? null) ? $config['query_params'] : [];
        $etiqueta = (string) ($config['etiqueta'] ?? 'registros');
        $formId = (string) ($config['form_id'] ?? '');
        $options = is_array($config['options'] ?? null) ? $config['options'] : [10, 15, 20, 25, 50, 100];

        unset($queryParams['pagina'], $queryParams['ajax'], $queryParams['con_paginacion']);
        $queryParams['por_pagina'] = $porPagina;

        $buildPageUrl = static function (int $page) use ($baseUrl, $queryParams): string {
            $params = array_merge($queryParams, ['pagina' => $page]);
            return $baseUrl . '?' . http_build_query($params);
        };

        $html = '<div class="d-flex flex-wrap align-items-center justify-content-between gap-3 p-3 border-top bg-light-subtle rounded-bottom">';
        $html .= '<div class="text-muted small">';
        if ($total > 0 && $mostrados > 0) {
            $desde = $offset + 1;
            $hasta = min($offset + $mostrados, $total);
            $html .= 'Mostrando <strong>' . $desde . '</strong> a <strong>' . $hasta . '</strong> de <strong>' . number_format($total) . '</strong> ' . htmlspecialchars($etiqueta, ENT_QUOTES, 'UTF-8');
        } else {
            $html .= 'Mostrando 0 ' . htmlspecialchars($etiqueta, ENT_QUOTES, 'UTF-8');
        }
        $html .= '</div>';

        $html .= '<div class="d-flex flex-wrap align-items-center gap-3">';
        $html .= render_selector_por_pagina($porPagina, $formId, $options);

        if ($totalPaginas > 1) {
            $html .= '<nav aria-label="Navegación de páginas"><ul class="pagination pagination-sm mb-0">';

            $prevDisabled = $paginaActual <= 1;
            $prevHref = $prevDisabled ? '#' : htmlspecialchars($buildPageUrl($paginaActual - 1), ENT_QUOTES, 'UTF-8');
            $prevAttr = $prevDisabled ? '' : ' data-page="' . ($paginaActual - 1) . '"';
            $html .= '<li class="page-item ' . ($prevDisabled ? 'disabled' : '') . '">';
            $html .= '<a class="page-link" href="' . $prevHref . '"' . $prevAttr . ' aria-label="Anterior"><i class="bi bi-chevron-left"></i> Anterior</a>';
            $html .= '</li>';

            $startPage = max(1, $paginaActual - 2);
            $endPage = min($totalPaginas, $paginaActual + 2);

            if ($startPage > 1) {
                $html .= '<li class="page-item"><a class="page-link" href="' . htmlspecialchars($buildPageUrl(1), ENT_QUOTES, 'UTF-8') . '" data-page="1">1</a></li>';
                if ($startPage > 2) {
                    $html .= '<li class="page-item disabled"><span class="page-link">…</span></li>';
                }
            }

            for ($i = $startPage; $i <= $endPage; $i++) {
                $activeClass = $i === $paginaActual ? ' active' : '';
                $html .= '<li class="page-item' . $activeClass . '">';
                $html .= '<a class="page-link" href="' . htmlspecialchars($buildPageUrl($i), ENT_QUOTES, 'UTF-8') . '" data-page="' . $i . '">' . $i . '</a>';
                $html .= '</li>';
            }

            if ($endPage < $totalPaginas) {
                if ($endPage < $totalPaginas - 1) {
                    $html .= '<li class="page-item disabled"><span class="page-link">…</span></li>';
                }
                $html .= '<li class="page-item"><a class="page-link" href="' . htmlspecialchars($buildPageUrl($totalPaginas), ENT_QUOTES, 'UTF-8') . '" data-page="' . $totalPaginas . '">' . $totalPaginas . '</a></li>';
            }

            $nextDisabled = $paginaActual >= $totalPaginas;
            $nextHref = $nextDisabled ? '#' : htmlspecialchars($buildPageUrl($paginaActual + 1), ENT_QUOTES, 'UTF-8');
            $nextAttr = $nextDisabled ? '' : ' data-page="' . ($paginaActual + 1) . '"';
            $html .= '<li class="page-item ' . ($nextDisabled ? 'disabled' : '') . '">';
            $html .= '<a class="page-link" href="' . $nextHref . '"' . $nextAttr . ' aria-label="Siguiente">Siguiente <i class="bi bi-chevron-right"></i></a>';
            $html .= '</li>';

            $html .= '</ul></nav>';
        }

        $html .= '</div></div>';

        return $html;
    }
}
