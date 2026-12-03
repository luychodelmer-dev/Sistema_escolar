(() => {
    const controllers = new WeakMap();
    const timers = new WeakMap();

    function resolveForm(element) {
        if (!element) return null;
        const form = element.form || element.closest('form[data-live-filter]');
        return form && form.matches('form[data-live-filter]') ? form : null;
    }

    function resetPageInput(form) {
        const pageInput = form.querySelector('input[name="pagina"]');
        if (pageInput) pageInput.value = '1';
    }

    async function updateTable(form, { updateHistory = true } = {}) {
        const target = document.querySelector(form.dataset.liveTarget || '');
        if (!target) return;

        controllers.get(form)?.abort();
        const controller = new AbortController();
        controllers.set(form, controller);
        const url = new URL(form.dataset.liveUrl || form.action || window.location.href, window.location.href);
        Array.from(form.elements).forEach((element) => {
            if (element.name) url.searchParams.delete(element.name);
        });
        new FormData(form).forEach((value, key) => {
            if (typeof value === 'string') url.searchParams.set(key, value);
        });
        const historyUrl = new URL(url.toString());
        url.searchParams.set(form.dataset.liveParam || 'ajax', form.dataset.liveAction || 'tabla');
        if (form.dataset.livePaginationTarget) {
            url.searchParams.set('con_paginacion', '1');
        }
        target.classList.add('is-updating');

        try {
            const response = await fetch(url, {
                headers: { Accept: 'application/json, text/html' },
                signal: controller.signal
            });
            if (!response.ok) throw new Error('No se pudo actualizar la tabla.');

            const contentType = response.headers.get('content-type') || '';
            let payload = null;

            if (contentType.includes('application/json')) {
                payload = await response.json();
                target.innerHTML = payload.html || '';
                if (form.dataset.livePaginationTarget && typeof payload.pagination_html === 'string') {
                    const paginationTarget = document.querySelector(form.dataset.livePaginationTarget);
                    if (paginationTarget) {
                        paginationTarget.innerHTML = payload.pagination_html;
                    }
                }
            } else {
                target.innerHTML = await response.text();
                const xOps = response.headers.get('X-Total-Operaciones');
                const xRec = response.headers.get('X-Total-Recaudado');
                const xSal = response.headers.get('X-Total-Saldo');
                if (xOps !== null || xRec !== null) {
                    payload = {
                        total_operaciones: xOps !== null ? parseInt(xOps, 10) : target.querySelectorAll('tr[data-pago-row]').length,
                        total_recaudado: xRec !== null ? parseFloat(xRec) : null,
                        total_saldo: xSal !== null ? parseFloat(xSal) : null,
                        periodo_texto: response.headers.get('X-Periodo-Texto') ? decodeURIComponent(response.headers.get('X-Periodo-Texto')) : '',
                        nivel_texto: response.headers.get('X-Nivel-Texto') ? decodeURIComponent(response.headers.get('X-Nivel-Texto')) : '',
                        concepto_texto: response.headers.get('X-Concepto-Texto') ? decodeURIComponent(response.headers.get('X-Concepto-Texto')) : '',
                    };
                }
            }

            if (updateHistory) {
                historyUrl.searchParams.delete('ajax');
                historyUrl.searchParams.delete('con_paginacion');
                window.history.replaceState({}, '', historyUrl.toString());
            }

            const eventDetail = payload || {
                total_operaciones: target.querySelectorAll('tr[data-pago-row], tr:not([data-empty="true"])').length
            };
            form.dispatchEvent(new CustomEvent('liveFilterUpdated', { detail: eventDetail, bubbles: true }));
            document.dispatchEvent(new CustomEvent('liveFilterUpdated', { detail: eventDetail, bubbles: true }));

            const countTarget = document.querySelector(form.dataset.liveCountTarget || '');
            if (countTarget && !form.dataset.customMetrics) {
                const count = typeof payload?.total_operaciones === 'number' && !Number.isNaN(payload.total_operaciones)
                    ? payload.total_operaciones
                    : Array.from(target.children).filter((row) => !row.querySelector('td[colspan]')).length;
                const singular = form.dataset.liveCountSingular || 'estudiante';
                const plural = form.dataset.liveCountPlural || (singular === 'estudiante' ? 'estudiantes' : singular + 's');
                const prefix = form.dataset.liveCountPrefix || '';
                countTarget.textContent = `${prefix}${count.toLocaleString()} ${count === 1 ? singular : plural}`;
            }
        } catch (error) {
            if (error.name !== 'AbortError') console.error(error);
        } finally {
            if (!controller.signal.aborted) target.classList.remove('is-updating');
        }
    }

    function scheduleUpdate(form, immediate = false) {
        clearTimeout(timers.get(form));
        if (immediate) {
            updateTable(form);
        } else {
            timers.set(form, setTimeout(() => updateTable(form), 220));
        }
    }

    document.addEventListener('input', (event) => {
        const form = resolveForm(event.target);
        if (!form) return;
        resetPageInput(form);
        scheduleUpdate(form);
    });

    document.addEventListener('change', (event) => {
        const form = resolveForm(event.target);
        if (!form) return;
        resetPageInput(form);
        scheduleUpdate(form, true);
    });

    document.addEventListener('submit', (event) => {
        const form = event.target.closest('form[data-live-filter]');
        if (!form) return;
        event.preventDefault();
        resetPageInput(form);
        scheduleUpdate(form, true);
    });

    document.addEventListener('reset', (event) => {
        const form = event.target.closest('form[data-live-filter]');
        if (!form) return;
        setTimeout(() => {
            form.querySelectorAll('input:not([type="hidden"])').forEach((input) => { input.value = ''; });
            form.querySelectorAll('select').forEach((select) => { select.value = ''; });
            resetPageInput(form);
            scheduleUpdate(form, true);
        }, 0);
    });

    document.addEventListener('click', (event) => {
        const pageLink = event.target.closest('.page-link[data-page]');
        if (!pageLink) return;
        const paginationWrap = pageLink.closest('[data-live-pagination-form]');
        if (!paginationWrap) return;
        const form = document.querySelector(paginationWrap.dataset.livePaginationForm);
        if (!form || !form.matches('form[data-live-filter]')) return;
        event.preventDefault();
        const pageInput = form.querySelector('input[name="pagina"]');
        if (pageInput) pageInput.value = pageLink.dataset.page || '1';
        scheduleUpdate(form, true);
    });
})();
