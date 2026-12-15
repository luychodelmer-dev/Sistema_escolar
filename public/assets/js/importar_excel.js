/**
 * Sistema Escolar - Script de Exportación e Importación Offline en Excel
 */
document.addEventListener('DOMContentLoaded', () => {
    const levelSelect = document.getElementById('dl-nivel');
    const gradeSelect = document.getElementById('dl-grado');
    const courseSelect = document.getElementById('dl-curso');
    const fileInput = document.getElementById('archivo_excel');
    const dropzoneTitle = document.getElementById('dropzone-title');

    const normalizeText = (txt) => (txt || '')
        .toString()
        .normalize('NFD')
        .replace(/[\u0300-\u036f]/g, '')
        .trim()
        .toUpperCase();

    const allCourseOptions = courseSelect
        ? Array.from(courseSelect.options)
            .filter((opt) => opt.value !== '')
            .map((opt) => ({
                value: opt.value,
                grado: opt.dataset.grado || '',
                text: opt.textContent.trim()
            }))
        : [];

    const syncCourses = () => {
        if (!courseSelect) return;
        const currentCourse = courseSelect.value;
        const selectedGradeOpt = gradeSelect?.selectedOptions?.[0] || null;
        const selectedLevelOpt = levelSelect?.selectedOptions?.[0] || null;

        const gradeName = selectedGradeOpt && selectedGradeOpt.value ? normalizeText(selectedGradeOpt.dataset.gradoNombre) : '';
        const gradeLevelName = selectedGradeOpt && selectedGradeOpt.value ? normalizeText(selectedGradeOpt.dataset.nivelNombre) : '';
        const levelName = gradeLevelName || (selectedLevelOpt && selectedLevelOpt.value ? normalizeText(selectedLevelOpt.textContent) : '');

        courseSelect.replaceChildren(new Option('Seleccionar luego en Excel', ''));

        const matching = allCourseOptions.filter((item) => {
            const cGrado = normalizeText(item.grado);
            if (gradeName) {
                const pref = `${gradeLevelName} - ${gradeName}`;
                return cGrado === pref || cGrado === gradeName || (gradeLevelName && cGrado.startsWith(gradeLevelName) && cGrado.includes(gradeName));
            }
            if (levelName) {
                return cGrado.startsWith(levelName) || cGrado.includes(levelName);
            }
            return true;
        });

        matching.forEach((item) => {
            const opt = new Option(item.text, item.value);
            opt.dataset.grado = item.grado;
            if (item.value === currentCourse) {
                opt.selected = true;
            }
            courseSelect.add(opt);
        });
    };

    if (levelSelect && gradeSelect) {
        const allGradeOptions = Array.from(gradeSelect.options)
            .filter((opt) => opt.value !== '')
            .map((opt) => ({
                value: opt.value,
                nivelId: opt.dataset.nivelId || '',
                nivelNombre: opt.dataset.nivelNombre || '',
                gradoNombre: opt.dataset.gradoNombre || opt.textContent.trim()
            }));

        const syncGrades = () => {
            const selectedLevel = levelSelect.value;
            const currentValue = gradeSelect.value;
            gradeSelect.replaceChildren(new Option('Todos los grados', ''));

            const matching = selectedLevel
                ? allGradeOptions.filter((opt) => opt.nivelId === selectedLevel)
                : allGradeOptions;

            matching.forEach((item) => {
                const label = selectedLevel ? item.gradoNombre : `${item.nivelNombre} - ${item.gradoNombre}`;
                const option = new Option(label, item.value);
                option.dataset.nivelId = item.nivelId;
                option.dataset.nivelNombre = item.nivelNombre;
                option.dataset.gradoNombre = item.gradoNombre;
                if (item.value === currentValue) {
                    option.selected = true;
                }
                gradeSelect.add(option);
            });
            syncCourses();
        };

        levelSelect.addEventListener('change', syncGrades);
        gradeSelect.addEventListener('change', syncCourses);
        syncGrades();
    } else {
        syncCourses();
    }

    if (fileInput && dropzoneTitle) {
        fileInput.addEventListener('change', () => {
            const file = fileInput.files?.[0];
            dropzoneTitle.textContent = file
                ? `Archivo seleccionado: ${file.name}`
                : 'Selecciona tu archivo Excel (.xlsx) o CSV';
        });
    }
});
