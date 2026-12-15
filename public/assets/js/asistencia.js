/**
 * Script del módulo de Control de Asistencia
 */
document.addEventListener('DOMContentLoaded', () => {
    const nivelSelect = document.getElementById('asist-nivel');
    const gradoSelect = document.getElementById('asist-grado');
    const seccionSelect = document.getElementById('asist-seccion');
    const cursoSelect = document.getElementById('asist-curso');

    const aplicarColorEstado = (selectEl) => {
        if (!selectEl) return;
        selectEl.classList.remove('estado-Presente', 'estado-Tardanza', 'estado-Falta', 'estado-Justificada');
        if (selectEl.value) {
            selectEl.classList.add(`estado-${selectEl.value}`);
        }
    };

    document.querySelectorAll('.estado-select-asistencia').forEach((sel) => {
        aplicarColorEstado(sel);
        sel.addEventListener('change', () => aplicarColorEstado(sel));
    });

    const btnTodosPresente = document.getElementById('btn-todos-presente');
    if (btnTodosPresente) {
        btnTodosPresente.addEventListener('click', () => {
            document.querySelectorAll('.estado-select-asistencia').forEach((sel) => {
                sel.value = 'Presente';
                aplicarColorEstado(sel);
            });
        });
    }

    const btnLimpiarEstados = document.getElementById('btn-limpiar-estados');
    if (btnLimpiarEstados) {
        btnLimpiarEstados.addEventListener('click', () => {
            document.querySelectorAll('.estado-select-asistencia').forEach((sel) => {
                sel.value = '';
                aplicarColorEstado(sel);
            });
        });
    }

    const cargarOpciones = async (url, target, defaultLabel, emptyMsg) => {
        if (!target) return;
        target.disabled = true;
        try {
            const resp = await fetch(url, { headers: { Accept: 'application/json' } });
            const data = await resp.json();
            target.replaceChildren(new Option(defaultLabel, ''));
            if (Array.isArray(data) && data.length > 0) {
                data.forEach((item) => {
                    target.add(new Option(item.nombre, item.id));
                });
            } else if (emptyMsg) {
                const opt = new Option(emptyMsg, '');
                opt.disabled = true;
                target.add(opt);
            }
        } catch (err) {
            console.error('Error cargando filtros de asistencia:', err);
        } finally {
            target.disabled = false;
        }
    };

    if (nivelSelect && gradoSelect) {
        nivelSelect.addEventListener('change', async () => {
            const nivelId = nivelSelect.value;
            await cargarOpciones(
                `asistencia.php?ajax=grados&id=${encodeURIComponent(nivelId)}`,
                gradoSelect,
                'Seleccionar grado...',
                'Sin grados'
            );
            if (seccionSelect) {
                seccionSelect.replaceChildren(new Option('Todas las secciones', ''));
            }
            if (cursoSelect) {
                cursoSelect.replaceChildren(new Option('Seleccionar curso...', ''));
            }
        });
    }

    if (gradoSelect) {
        gradoSelect.addEventListener('change', async () => {
            const gradoId = gradoSelect.value;
            if (!gradoId) {
                if (seccionSelect) seccionSelect.replaceChildren(new Option('Todas las secciones', ''));
                if (cursoSelect) cursoSelect.replaceChildren(new Option('Seleccionar curso...', ''));
                return;
            }
            await Promise.all([
                cargarOpciones(
                    `asistencia.php?ajax=secciones&id=${encodeURIComponent(gradoId)}`,
                    seccionSelect,
                    'Todas las secciones',
                    ''
                ),
                cargarOpciones(
                    `asistencia.php?ajax=cursos&id=${encodeURIComponent(gradoId)}`,
                    cursoSelect,
                    'Seleccionar curso...',
                    'Sin cursos asignados'
                )
            ]);
        });
    }
});
