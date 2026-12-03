/**
 * Sistema Escolar - Script de Exportación e Importación Offline en Excel
 */
document.addEventListener('DOMContentLoaded', () => {
    const levelSelect = document.getElementById('dl-nivel');
    const gradeSelect = document.getElementById('dl-grado');
    const fileInput = document.getElementById('archivo_excel');
    const dropzoneTitle = document.getElementById('dropzone-title');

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
        };

        levelSelect.addEventListener('change', syncGrades);
        syncGrades();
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
