/**
 * Sistema Escolar - Script de Gestión de Matrículas
 */
document.addEventListener('DOMContentLoaded', () => {
    const estudianteIdInput = document.getElementById('estudiante_id');
    const buscarEstudianteInput = document.getElementById('buscar-estudiante');
    const estudianteSugerencias = document.getElementById('estudiante-sugerencias');
    const buscarEstudianteWrap = document.getElementById('buscar-estudiante-wrap');
    const buscarHermanoInput = document.getElementById('buscar-hermano');
    const buscarHermanoWrap = document.getElementById('buscar-hermano-wrap');
    const hermanoIdInput = document.getElementById('hermano_id');
    const hermanoSugerencias = document.getElementById('hermano-sugerencias');
    const familyContactFields = document.getElementById('family-contact-fields');
    const familyPrefixes = ['padre', 'madre', 'emergencia'];
    const studentDataInputs = ['nombres', 'apellido_paterno', 'apellido_materno', 'dni'].map((id) => document.getElementById(id));
    const studentSexoInput = document.getElementById('sexo');
    const studentCorreoInput = document.getElementById('correo');
    const studentModeRadios = document.querySelectorAll('input[name="modo_estudiante"]');
    const matriculaForm = document.getElementById('matricula-form');
    const bloqueEstudianteDatos = document.getElementById('bloque-estudiante-datos');
    const bloqueAcademico = document.getElementById('bloque-academico');
    const bloqueGuardar = document.getElementById('bloque-guardar');
    const hintPaso1 = document.getElementById('hint-paso-1');
    const hintPaso2 = document.getElementById('hint-paso-2');
    const hintPaso3 = document.getElementById('hint-paso-3');
    const stepPills = [
        document.getElementById('step-pill-1'),
        document.getElementById('step-pill-2'),
        document.getElementById('step-pill-3')
    ];
    const familyToggleButtons = document.querySelectorAll('[data-family-toggle]');
    const familyCards = {};
    familyPrefixes.forEach((prefix) => {
        familyCards[prefix] = document.querySelector(`[data-family-card="${prefix}"]`);
    });
    const openFamilyCards = new Set();

    let studentSearchTimer;
    let studentSearchRequest;
    let studentDataRequest;
    let siblingSearchTimer;
    let siblingSearchRequest;

    const yearSelect = document.getElementById('anio');
    const levelSelect = document.getElementById('nivel_id');
    const gradeSelect = document.getElementById('grado_id');
    const sectionSelect = document.getElementById('seccion_id');
    const gradeSectionInput = document.getElementById('grado_seccion_id');

    const filterForm = document.getElementById('matriculas-filter-form');
    const filterLevelSelect = document.getElementById('filtro-nivel');
    const filterGradeSelect = document.getElementById('filtro-grado');

    if (filterLevelSelect && filterGradeSelect) {
        const allFilterGradeOptions = Array.from(filterGradeSelect.options)
            .filter((opt) => opt.value !== '')
            .map((opt) => ({
                value: opt.value,
                nivelId: opt.dataset.nivelId || '',
                nivelNombre: opt.dataset.nivelNombre || '',
                gradoNombre: opt.dataset.gradoNombre || opt.textContent.trim()
            }));

        const syncFilterGrades = () => {
            const selectedNivel = filterLevelSelect.value;
            const currentGrade = filterGradeSelect.value;
            filterGradeSelect.replaceChildren(new Option('Todos los grados', ''));

            const matching = selectedNivel
                ? allFilterGradeOptions.filter((opt) => opt.nivelId === selectedNivel)
                : allFilterGradeOptions;

            matching.forEach((item) => {
                const label = selectedNivel ? item.gradoNombre : `${item.nivelNombre} - ${item.gradoNombre}`;
                const option = new Option(label, item.value);
                option.dataset.nivelId = item.nivelId;
                option.dataset.nivelNombre = item.nivelNombre;
                option.dataset.gradoNombre = item.gradoNombre;
                if (item.value === currentGrade) {
                    option.selected = true;
                }
                filterGradeSelect.add(option);
            });
        };

        filterLevelSelect.addEventListener('change', syncFilterGrades);
        if (filterForm) {
            filterForm.addEventListener('reset', () => {
                setTimeout(() => {
                    filterLevelSelect.value = '';
                    filterGradeSelect.value = '';
                    syncFilterGrades();
                }, 0);
            });
        }
        syncFilterGrades();
    }

    if (!estudianteIdInput || !buscarEstudianteInput) return;

    function getCurrentMode() {
        const checked = document.querySelector('input[name="modo_estudiante"]:checked');
        return checked ? checked.value : (estudianteIdInput.value ? 'existente' : 'nuevo');
    }

    function getContactFieldValue(prefix, field) {
        const el = document.getElementById(`${prefix}_${field}`);
        return el ? el.value.trim() : '';
    }

    function contactHasAnyData(prefix) {
        const fields = prefix === 'emergencia'
            ? ['dni', 'nombres', 'apellido_paterno', 'apellido_materno', 'parentesco', 'celular']
            : ['dni', 'nombres', 'apellido_paterno', 'apellido_materno', 'celular'];
        const radio = document.querySelector(`input[name="apoderado_principal"][value="${prefix}"]`);
        return Boolean(radio?.checked) || fields.some((field) => getContactFieldValue(prefix, field) !== '');
    }

    function isContactComplete(prefix) {
        const dni = getContactFieldValue(prefix, 'dni');
        const nombres = getContactFieldValue(prefix, 'nombres');
        const paterno = getContactFieldValue(prefix, 'apellido_paterno');
        const celular = getContactFieldValue(prefix, 'celular');
        if (!/^\d{8}$/.test(dni) || nombres === '' || paterno === '') {
            return false;
        }
        if (prefix === 'emergencia') {
            const parentesco = getContactFieldValue(prefix, 'parentesco');
            return parentesco !== '' && /^\d{9}$/.test(celular);
        }
        return celular === '' || /^\d{9}$/.test(celular);
    }

    function isStep1Complete() {
        if (getCurrentMode() === 'existente') {
            return estudianteIdInput.value.trim() !== '';
        }
        const [nombresEl, paternoEl, maternoEl, dniEl] = studentDataInputs;
        const dniVal = dniEl ? dniEl.value.trim() : '';
        return Boolean(
            nombresEl?.value.trim()
            && paternoEl?.value.trim()
            && maternoEl?.value.trim()
            && /^\d{8}$/.test(dniVal)
        );
    }

    function isStep2Complete() {
        return Boolean(
            levelSelect?.value
            && gradeSelect?.value
            && sectionSelect?.value
            && (!yearSelect || yearSelect.value)
        );
    }

    function isStep3Complete() {
        const selectedPrimary = document.querySelector('input[name="apoderado_principal"]:checked');
        if (!selectedPrimary || !isContactComplete(selectedPrimary.value)) {
            return false;
        }
        // Si otro responsable abierto tiene algún dato ingresado, también debe quedar válido
        return familyPrefixes.every((prefix) => !contactHasAnyData(prefix) || isContactComplete(prefix));
    }

    function setStepPillState(pill, state) {
        if (!pill) return;
        pill.classList.remove('is-active', 'is-done');
        if (state === 'done') pill.classList.add('is-done');
        if (state === 'active') pill.classList.add('is-active');
    }

    function ensureInitialFamilySelection() {
        openFamilyCards.clear();
        familyPrefixes.forEach((prefix) => {
            if (contactHasAnyData(prefix)) {
                openFamilyCards.add(prefix);
            }
        });
        if (openFamilyCards.size === 0) {
            openFamilyCards.add('padre');
        }
    }

    function syncFamilyCards() {
        const labels = {
            padre: 'Padre',
            madre: 'Madre',
            emergencia: 'Contacto de emergencia'
        };
        familyPrefixes.forEach((prefix) => {
            const card = familyCards[prefix];
            const hasData = contactHasAnyData(prefix);
            if (hasData) openFamilyCards.add(prefix);
            const isOpen = openFamilyCards.has(prefix);

            if (card) {
                card.classList.toggle('d-none', !isOpen);
                const radio = card.querySelector('input[name="apoderado_principal"]');
                if (radio) {
                    radio.required = isOpen && Boolean(familyContactFields && !familyContactFields.classList.contains('d-none'));
                }
            }

            const btn = document.querySelector(`[data-family-toggle="${prefix}"]`);
            if (btn) {
                const completo = hasData && isContactComplete(prefix);
                btn.classList.toggle('btn-primary', isOpen && !completo);
                btn.classList.toggle('btn-success', completo);
                btn.classList.toggle('btn-outline-secondary', !isOpen && !completo);

                const iconClass = completo
                    ? 'bi-check-circle-fill'
                    : (isOpen ? 'bi-dash-circle' : 'bi-plus-circle');
                btn.innerHTML = `<i class="bi ${iconClass}"></i> ${labels[prefix]}`;
            }
        });
    }

    function syncProgressiveFlow() {
        const mode = getCurrentMode();
        const step1Ok = isStep1Complete();
        const step2Ok = isStep2Complete();
        const hasAcademicPreload = Boolean(levelSelect?.value || gradeSelect?.value || sectionSelect?.value);
        const hasFamilyPreload = familyPrefixes.some((prefix) => contactHasAnyData(prefix));

        if (bloqueEstudianteDatos) {
            const showStudentFields = mode === 'nuevo' || step1Ok;
            bloqueEstudianteDatos.classList.toggle('d-none', !showStudentFields);
        }

        const showAcademic = step1Ok || hasAcademicPreload;
        if (bloqueAcademico) {
            bloqueAcademico.classList.toggle('d-none', !showAcademic);
            [levelSelect, gradeSelect, sectionSelect, yearSelect].forEach((sel) => {
                if (sel) sel.required = showAcademic;
            });
        }

        const showFamily = (step1Ok && step2Ok) || hasFamilyPreload;
        if (familyContactFields) {
            familyContactFields.classList.toggle('d-none', !showFamily);
        }

        syncFamilyCards();
        const step3Ok = showFamily && isStep3Complete();

        if (hintPaso1) {
            hintPaso1.classList.toggle('d-none', step1Ok);
            const hintBox = hintPaso1.querySelector('.step-hint');
            if (hintBox) {
                hintBox.innerHTML = mode === 'existente'
                    ? '<i class="bi bi-arrow-up-circle text-primary me-1"></i> Busca y selecciona al estudiante registrado para cargar sus datos académicos y familiares.'
                    : '<i class="bi bi-arrow-down-circle text-primary me-1"></i> Completa los nombres, apellidos y DNI (8 dígitos) del estudiante para continuar con <strong>Nivel, Grado y Sección</strong>.';
            }
        }
        if (hintPaso2) {
            hintPaso2.classList.toggle('d-none', step2Ok);
        }
        if (hintPaso3) {
            hintPaso3.classList.toggle('d-none', step3Ok);
        }
        if (bloqueGuardar) {
            bloqueGuardar.classList.toggle('d-none', !step3Ok);
        }

        setStepPillState(stepPills[0], step1Ok ? 'done' : 'active');
        setStepPillState(stepPills[1], step2Ok ? 'done' : (showAcademic ? 'active' : 'pending'));
        setStepPillState(stepPills[2], step3Ok ? 'done' : (showFamily ? 'active' : 'pending'));
    }

    familyToggleButtons.forEach((btn) => {
        btn.addEventListener('click', () => {
            const prefix = btn.dataset.familyToggle;
            if (!prefix) return;
            if (openFamilyCards.has(prefix)) {
                if (contactHasAnyData(prefix) && openFamilyCards.size === 1) {
                    return;
                }
                if (!contactHasAnyData(prefix) && openFamilyCards.size > 1) {
                    openFamilyCards.delete(prefix);
                } else if (!contactHasAnyData(prefix) && openFamilyCards.size === 1) {
                    return;
                } else if (openFamilyCards.size > 1) {
                    openFamilyCards.delete(prefix);
                }
            } else {
                openFamilyCards.add(prefix);
                const firstInput = document.getElementById(`${prefix}_dni`);
                setTimeout(() => firstInput?.focus(), 30);
            }
            syncProgressiveFlow();
        });
    });

    function clearFamilyData() {
        familyPrefixes.forEach((prefix) => {
            ['dni', 'nombres', 'apellido_paterno', 'apellido_materno', 'celular'].forEach((field) => {
                const el = document.getElementById(`${prefix}_${field}`);
                if (el) el.value = '';
            });
        });
        const em = document.getElementById('emergencia_parentesco');
        if (em) em.value = '';
        const emSexo = document.getElementById('emergencia_sexo');
        if (emSexo) emSexo.value = '';
        document.querySelectorAll('input[name="apoderado_principal"]').forEach((radio) => {
            radio.checked = false;
        });
        ensureInitialFamilySelection();
    }

    function fillFamilyData(family, lastMatricula) {
        clearFamilyData();
        const selectedResponsibleId = String(lastMatricula?.apoderado_principal_id ?? '');
        familyPrefixes.forEach((prefix) => {
            const contact = family?.[prefix];
            if (!contact) return;
            ['dni', 'nombres', 'apellido_paterno', 'apellido_materno', 'celular'].forEach((field) => {
                const el = document.getElementById(`${prefix}_${field}`);
                if (el) el.value = contact[field] ?? '';
            });
            if (prefix === 'emergencia') {
                const em = document.getElementById('emergencia_parentesco');
                if (em) em.value = contact.parentesco ?? '';
                const emSexo = document.getElementById('emergencia_sexo');
                if (emSexo) emSexo.value = contact.sexo ?? '';
            }
            const radio = document.querySelector(`input[name="apoderado_principal"][value="${prefix}"]`);
            if (radio && (String(contact.id) === selectedResponsibleId || contact.es_apoderado === true || contact.es_apoderado === 't')) {
                radio.checked = true;
            }
        });
        ensureInitialFamilySelection();
        syncProgressiveFlow();
    }

    function setStudentMode(mode, clear = true) {
        const existing = mode === 'existente';
        if (buscarEstudianteWrap) buscarEstudianteWrap.classList.toggle('d-none', !existing);
        if (buscarHermanoWrap) buscarHermanoWrap.classList.toggle('d-none', existing);
        studentDataInputs.forEach((input) => {
            if (input) {
                input.readOnly = existing;
                if (clear) input.value = '';
            }
        });
        if (studentSexoInput && clear) studentSexoInput.value = '';
        if (studentCorreoInput && clear) studentCorreoInput.value = '';
        if (!existing && clear) {
            estudianteIdInput.value = '';
            clearFamilyData();
            buscarEstudianteInput.value = '';
            if (estudianteSugerencias) estudianteSugerencias.replaceChildren();
        }
        if (existing && clear) {
            estudianteIdInput.value = '';
            clearFamilyData();
            if (hermanoIdInput) hermanoIdInput.value = '';
            if (buscarHermanoInput) buscarHermanoInput.value = '';
            if (hermanoSugerencias) hermanoSugerencias.replaceChildren();
        }
        syncProgressiveFlow();
    }

    studentModeRadios.forEach((radio) => {
        radio.addEventListener('change', () => setStudentMode(radio.value));
    });
    studentDataInputs.forEach((input) => {
        if (input) {
            input.addEventListener('input', syncProgressiveFlow);
            input.addEventListener('change', syncProgressiveFlow);
        }
    });
    if (familyContactFields) {
        familyContactFields.addEventListener('input', syncProgressiveFlow);
        familyContactFields.addEventListener('change', syncProgressiveFlow);
    }
    if (matriculaForm) {
        matriculaForm.addEventListener('submit', (e) => {
            if (!isStep1Complete() || !isStep2Complete() || !isStep3Complete()) {
                e.preventDefault();
                syncProgressiveFlow();
                if (!isStep1Complete()) {
                    const target = getCurrentMode() === 'existente' ? buscarEstudianteInput : studentDataInputs.find((el) => el && !el.value.trim());
                    target?.focus();
                } else if (!isStep2Complete()) {
                    const target = [levelSelect, gradeSelect, sectionSelect].find((el) => el && !el.value);
                    target?.focus();
                }
            }
        });
    }
    ensureInitialFamilySelection();
    setStudentMode(estudianteIdInput.value ? 'existente' : 'nuevo', false);

    buscarEstudianteInput.addEventListener('input', () => {
        estudianteIdInput.value = '';
        studentDataRequest?.abort();
        studentDataInputs.forEach((input) => { if (input) input.value = ''; });
        clearFamilyData();
        syncProgressiveFlow();
        if (estudianteSugerencias) estudianteSugerencias.replaceChildren();
        clearTimeout(studentSearchTimer);
        studentSearchRequest?.abort();
        const term = buscarEstudianteInput.value.trim();
        if (term.length < 2) return;

        studentSearchTimer = setTimeout(async () => {
            studentSearchRequest = new AbortController();
            try {
                const query = new URLSearchParams({ ajax: 'buscar_estudiantes', q: term });
                const response = await fetch(`matriculas.php?${query}`, { signal: studentSearchRequest.signal });
                if (!response.ok) throw new Error('No se pudieron buscar estudiantes.');
                const estudiantes = await response.json();
                estudiantes.forEach((estudiante) => {
                    const opcion = document.createElement('button');
                    opcion.type = 'button';
                    opcion.className = 'list-group-item list-group-item-action';
                    opcion.textContent = `${estudiante.apellido_paterno} ${estudiante.apellido_materno}, ${estudiante.nombres} · DNI ${estudiante.dni}`;
                    opcion.addEventListener('click', () => {
                        estudianteIdInput.value = estudiante.id;
                        if (studentDataInputs[0]) studentDataInputs[0].value = estudiante.nombres;
                        if (studentDataInputs[1]) studentDataInputs[1].value = estudiante.apellido_paterno;
                        if (studentDataInputs[2]) studentDataInputs[2].value = estudiante.apellido_materno;
                        if (studentDataInputs[3]) studentDataInputs[3].value = estudiante.dni;
                        if (studentSexoInput) studentSexoInput.value = estudiante.sexo || '';
                        if (studentCorreoInput) studentCorreoInput.value = estudiante.correo || '';
                        buscarEstudianteInput.value = opcion.textContent;
                        if (estudianteSugerencias) estudianteSugerencias.replaceChildren();
                        syncProgressiveFlow();
                        loadExistingStudent(estudiante.id);
                    });
                    if (estudianteSugerencias) estudianteSugerencias.append(opcion);
                });
                if (!estudiantes.length && estudianteSugerencias) {
                    const empty = document.createElement('div');
                    empty.className = 'list-group-item text-muted';
                    empty.textContent = 'No se encontraron estudiantes.';
                    estudianteSugerencias.append(empty);
                }
            } catch (error) {
                if (error.name !== 'AbortError') console.error(error);
            }
        }, 250);
    });

    async function loadExistingStudent(id, { populateStudent = true, populateHistory = true } = {}) {
        studentDataRequest?.abort();
        studentDataRequest = new AbortController();
        try {
            const response = await fetch(`matriculas.php?ajax=cargar_estudiante&id=${encodeURIComponent(id)}`, {
                signal: studentDataRequest.signal
            });
            const data = await response.json();
            if (!response.ok) throw new Error(data.error || 'No se pudieron cargar los datos del estudiante.');

            const student = data.student;
            if (populateStudent) {
                if (studentDataInputs[0]) studentDataInputs[0].value = student.nombres;
                if (studentDataInputs[1]) studentDataInputs[1].value = student.apellido_paterno;
                if (studentDataInputs[2]) studentDataInputs[2].value = student.apellido_materno;
                if (studentDataInputs[3]) studentDataInputs[3].value = student.dni;
                if (studentSexoInput) studentSexoInput.value = student.sexo || '';
                if (studentCorreoInput) studentCorreoInput.value = student.correo || '';
            }
            fillFamilyData(data.family, data.last_matricula);
            if (populateHistory) populateAcademicHistory(data.last_matricula);
        } catch (error) {
            if (error.name === 'AbortError') return;
            console.error(error);
            const message = document.createElement('div');
            message.className = 'alert alert-danger mt-2';
            message.textContent = error.message;
            const target = populateStudent ? estudianteSugerencias : hermanoSugerencias;
            if (target) target.replaceChildren(message);
            if (!populateStudent && hermanoIdInput) hermanoIdInput.value = '';
        }
    }

    if (buscarHermanoInput) {
        buscarHermanoInput.addEventListener('input', () => {
            if (hermanoIdInput) hermanoIdInput.value = '';
            clearTimeout(siblingSearchTimer);
            siblingSearchRequest?.abort();
            studentDataRequest?.abort();
            if (hermanoSugerencias) hermanoSugerencias.replaceChildren();
            const term = buscarHermanoInput.value.trim();
            if (term.length < 2) return;

            siblingSearchTimer = setTimeout(async () => {
                siblingSearchRequest = new AbortController();
                try {
                    const query = new URLSearchParams({ ajax: 'buscar_estudiantes', q: term });
                    const response = await fetch(`matriculas.php?${query}`, { signal: siblingSearchRequest.signal });
                    if (!response.ok) throw new Error('No se pudieron buscar hermanos.');
                    const estudiantes = await response.json();
                    estudiantes.forEach((hermano) => {
                        const opcion = document.createElement('button');
                        opcion.type = 'button';
                        opcion.className = 'list-group-item list-group-item-action';
                        opcion.textContent = `${hermano.apellido_paterno} ${hermano.apellido_materno}, ${hermano.nombres} · DNI ${hermano.dni}`;
                        opcion.addEventListener('click', async () => {
                            if (hermanoIdInput) hermanoIdInput.value = hermano.id;
                            buscarHermanoInput.value = opcion.textContent;
                            if (hermanoSugerencias) hermanoSugerencias.replaceChildren();
                            estudianteIdInput.value = '';
                            studentModeRadios.forEach((radio) => { radio.checked = radio.value === 'nuevo'; });
                            setStudentMode('nuevo', false);
                            try {
                                await loadExistingStudent(hermano.id, { populateStudent: false, populateHistory: false });
                            } catch (error) {
                                if (hermanoIdInput) hermanoIdInput.value = '';
                                console.error(error);
                            }
                        });
                        if (hermanoSugerencias) hermanoSugerencias.append(opcion);
                    });
                    if (!estudiantes.length && hermanoSugerencias) {
                        const empty = document.createElement('div');
                        empty.className = 'list-group-item text-muted';
                        empty.textContent = 'No se encontraron estudiantes.';
                        hermanoSugerencias.append(empty);
                    }
                } catch (error) {
                    if (error.name !== 'AbortError') console.error(error);
                }
            }, 250);
        });
    }

    const allGradeOptions = gradeSelect
        ? Array.from(gradeSelect.options)
            .filter((opt) => opt.value !== '')
            .map((opt) => ({
                value: opt.value,
                label: opt.textContent.trim(),
                nivelId: opt.dataset.nivelId || '',
                numero: opt.dataset.numero || ''
            }))
        : [];

    const allSectionOptions = sectionSelect
        ? Array.from(sectionSelect.options)
            .filter((opt) => opt.value !== '')
            .map((opt) => ({
                value: opt.value,
                label: opt.textContent.trim(),
                gradoId: opt.dataset.gradoId || '',
                gradoSeccionId: opt.dataset.gradoSeccionId || ''
            }))
        : [];

    const updateGrades = () => {
        if (!gradeSelect || !levelSelect) return;
        const selectedNivel = levelSelect.value;
        const currentValue = gradeSelect.value;
        gradeSelect.replaceChildren(new Option(selectedNivel ? 'Seleccionar grado' : 'Primero elige un nivel', ''));
        if (selectedNivel) {
            allGradeOptions
                .filter((opt) => opt.nivelId === selectedNivel)
                .forEach((opt) => {
                    const option = new Option(opt.label, opt.value);
                    option.dataset.nivelId = opt.nivelId;
                    option.dataset.numero = opt.numero;
                    if (opt.value === currentValue) option.selected = true;
                    gradeSelect.add(option);
                });
        }
        gradeSelect.disabled = !selectedNivel;
        updateSections();
    };

    const updateSections = () => {
        if (!sectionSelect || !gradeSelect) return;
        const selectedGrade = gradeSelect.value;
        const currentValue = sectionSelect.value;
        sectionSelect.replaceChildren(new Option(selectedGrade ? 'Seleccionar sección' : 'Primero elige un grado', ''));
        if (selectedGrade) {
            allSectionOptions
                .filter((opt) => opt.gradoId === selectedGrade)
                .forEach((opt) => {
                    const option = new Option(opt.label, opt.value);
                    option.dataset.gradoId = opt.gradoId;
                    option.dataset.gradoSeccionId = opt.gradoSeccionId;
                    if (opt.value === currentValue) option.selected = true;
                    sectionSelect.add(option);
                });
        }
        sectionSelect.disabled = !selectedGrade;
        const selected = sectionSelect.selectedOptions[0];
        if (!selected || !selected.value) {
            sectionSelect.value = '';
            if (gradeSectionInput) gradeSectionInput.value = '';
        } else if (gradeSectionInput) {
            gradeSectionInput.value = selected.dataset.gradoSeccionId || '';
        }
    };

    if (levelSelect && gradeSelect && sectionSelect) {
        levelSelect.addEventListener('change', () => {
            updateGrades();
            syncProgressiveFlow();
        });
        gradeSelect.addEventListener('change', () => {
            updateSections();
            syncProgressiveFlow();
        });
        sectionSelect.addEventListener('change', () => {
            updateSections();
            syncProgressiveFlow();
        });
        if (yearSelect) {
            yearSelect.addEventListener('change', syncProgressiveFlow);
        }
        updateGrades();
        syncProgressiveFlow();
    }

    function populateAcademicHistory(lastMatricula) {
        if (!levelSelect || !gradeSelect || !sectionSelect) return;
        if (!lastMatricula?.nivel_id) {
            levelSelect.value = '';
            gradeSelect.value = '';
            sectionSelect.value = '';
            if (gradeSectionInput) gradeSectionInput.value = '';
            updateGrades();
            syncProgressiveFlow();
            return;
        }
        gradeSelect.value = '';
        sectionSelect.value = '';
        if (gradeSectionInput) gradeSectionInput.value = '';
        levelSelect.value = String(lastMatricula.nivel_id);
        updateGrades();

        const gradeOptions = Array.from(gradeSelect.options).filter((option) => !option.hidden && option.value);
        const nextGrade = gradeOptions.find((option) =>
            Number(option.dataset.numero) === Number(lastMatricula.grado_numero) + 1
        );
        const previousGrade = gradeOptions.find((option) => option.value === String(lastMatricula.grado_id));
        const chosenGrade = nextGrade || previousGrade;
        if (!chosenGrade) {
            syncProgressiveFlow();
            return;
        }
        gradeSelect.value = chosenGrade.value;
        updateSections();

        const visibleSections = Array.from(sectionSelect.options).filter((option) => !option.hidden && option.value);
        const previousSection = visibleSections.find((option) => option.value === String(lastMatricula.seccion_id));
        sectionSelect.value = (previousSection || visibleSections[0])?.value || '';
        updateSections();
        syncProgressiveFlow();
    }
});
