/**
 * Sistema Escolar - Script de Panel de Auditoría
 */
document.addEventListener('DOMContentLoaded', () => {
    const auditFilters = document.getElementById('audit-filters');
    const auditRows = document.getElementById('audit-rows');
    const auditPagination = document.getElementById('audit-pagination');
    const auditCountBadge = document.getElementById('audit-count-badge');
    const activitySummary = document.getElementById('activitySummary');
    const pageInput = auditFilters?.querySelector('input[name="pagina"]');
    let auditRequest;
    let auditTimer;

    function resetPage() {
        if (pageInput) pageInput.value = '1';
    }

    async function loadActivityChart() {
        const canvas = document.getElementById('activityChart');
        if (!canvas || typeof Chart === 'undefined') return;

        try {
            const response = await fetch('auditoria.php?ajax=grafico', {
                headers: { Accept: 'application/json' }
            });
            if (!response.ok) throw new Error('No se pudo cargar el gráfico de actividad.');
            const activity = await response.json();
            const highestIndex = activity.data.reduce(
                (highest, count, index) => highest === -1 || count > activity.data[highest] ? index : highest,
                -1
            );
            if (activitySummary) {
                activitySummary.textContent = highestIndex >= 0 && activity.data[highestIndex] > 0
                    ? `Más cambios: ${activity.labels[highestIndex]} (${activity.data[highestIndex]})`
                    : 'Aún no hay cambios registrados.';
            }
            new Chart(canvas, {
                type: 'bar',
                data: {
                    labels: activity.labels,
                    datasets: [{
                        label: 'Acciones registradas',
                        data: activity.data,
                        backgroundColor: '#3b82f6'
                    }]
                },
                options: {
                    responsive: true,
                    maintainAspectRatio: false,
                    scales: { y: { beginAtZero: true, ticks: { precision: 0 } } }
                }
            });
        } catch (error) {
            if (activitySummary) {
                activitySummary.textContent = 'Error al cargar el gráfico de actividad.';
            }
            console.error(error);
        }
    }

    async function refreshAudit() {
        if (!auditFilters || !auditRows) return;
        auditRequest?.abort();
        auditRequest = new AbortController();
        const query = new URLSearchParams(new FormData(auditFilters));
        const historyQuery = new URLSearchParams(query);
        query.set('ajax', 'tabla');
        query.set('con_paginacion', '1');
        try {
            const response = await fetch(`auditoria.php?${query}`, {
                headers: { Accept: 'application/json, text/html' },
                signal: auditRequest.signal
            });
            if (!response.ok) throw new Error('No se pudo actualizar la auditoría.');
            const contentType = response.headers.get('content-type') || '';
            if (contentType.includes('application/json')) {
                const payload = await response.json();
                auditRows.innerHTML = payload.html || '';
                if (auditPagination && typeof payload.pagination_html === 'string') {
                    auditPagination.innerHTML = payload.pagination_html;
                }
                if (auditCountBadge && typeof payload.total_operaciones === 'number') {
                    const n = payload.total_operaciones;
                    auditCountBadge.textContent = `${n.toLocaleString()} ${n === 1 ? 'registro' : 'registros'}`;
                }
            } else {
                auditRows.innerHTML = await response.text();
            }
            window.history.replaceState({}, '', `auditoria.php?${historyQuery}`);
        } catch (error) {
            if (error.name !== 'AbortError') {
                auditRows.innerHTML = '<tr><td colspan="6" class="text-danger text-center">Error al cargar los registros.</td></tr>';
                console.error(error);
            }
        }
    }

    loadActivityChart();

    if (auditFilters) {
        auditFilters.addEventListener('input', () => {
            resetPage();
            clearTimeout(auditTimer);
            auditTimer = setTimeout(refreshAudit, 250);
        });
        document.addEventListener('change', (event) => {
            const targetForm = event.target.form || event.target.closest('form');
            if (targetForm === auditFilters) {
                resetPage();
                refreshAudit();
            }
        });
    }

    if (auditPagination) {
        auditPagination.addEventListener('click', (event) => {
            const pageLink = event.target.closest('.page-link[data-page]');
            if (!pageLink) return;
            event.preventDefault();
            if (pageInput) pageInput.value = pageLink.dataset.page || '1';
            refreshAudit();
        });
    }
});
