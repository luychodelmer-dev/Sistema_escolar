/**
 * Sistema Escolar - Script de Gestión de Permisos y Usuarios
 */

function abrirModalContacto(id, nombre, correo, telefono, sexo = '') {
    const idInput = document.getElementById('modalContactUsuarioId');
    const nomEl = document.getElementById('modalContactNombre');
    const sexoSelect = document.getElementById('modalContactSexo');
    const corInput = document.getElementById('modalContactCorreo');
    const telInput = document.getElementById('modalContactTelefono');
    const modalEl = document.getElementById('editContactModal');

    if (idInput) idInput.value = id;
    if (nomEl) nomEl.textContent = nombre;
    if (sexoSelect) sexoSelect.value = sexo || '';
    if (corInput) corInput.value = correo || '';
    if (telInput) telInput.value = telefono || '';

    if (modalEl && typeof bootstrap !== 'undefined') {
        bootstrap.Modal.getOrCreateInstance(modalEl).show();
    }
}
window.abrirModalContacto = abrirModalContacto;

function abrirModalReset(id, nombre, correo) {
    const idInput = document.getElementById('modalResetUsuarioId');
    const nomEl = document.getElementById('modalResetNombre');
    const corEl = document.getElementById('modalResetCorreo');
    const newPass = document.getElementById('modalNewPassword');
    const confPass = document.getElementById('modalConfirmPassword');
    const modalEl = document.getElementById('resetPasswordModal');

    if (idInput) idInput.value = id;
    if (nomEl) nomEl.textContent = nombre;
    if (corEl) corEl.textContent = correo;
    if (newPass) newPass.value = '';
    if (confPass) confPass.value = '';

    if (modalEl && typeof bootstrap !== 'undefined') {
        const modal = bootstrap.Modal.getOrCreateInstance(modalEl);
        modal.show();
    }
}
window.abrirModalReset = abrirModalReset;

function generarPasswordSegura() {
    const chars = 'abcdefghjkmnpqrstuvwxyzABCDEFGHJKMNPQRSTUVWXYZ23456789!@#$';
    let pass = '';
    for (let i = 0; i < 10; i++) {
        pass += chars.charAt(Math.floor(Math.random() * chars.length));
    }
    const newPass = document.getElementById('modalNewPassword');
    const confPass = document.getElementById('modalConfirmPassword');
    if (newPass) newPass.value = pass;
    if (confPass) confPass.value = pass;
}
window.generarPasswordSegura = generarPasswordSegura;

function copiarCodigo(codigo, btn) {
    if (navigator.clipboard && navigator.clipboard.writeText) {
        navigator.clipboard.writeText(codigo).then(() => {
            const original = btn.innerHTML;
            btn.innerHTML = '<i class="bi bi-check2"></i> Copiado!';
            setTimeout(() => { btn.innerHTML = original; }, 2000);
        });
    } else {
        prompt('Copia el código:', codigo);
    }
}
window.copiarCodigo = copiarCodigo;

/**
 * Plantillas predefinidas de permisos por rol institucional
 */
const PLANTILLAS_PERMISOS = {
    docente: ['p_calificar', 'p_asistencias'],
    caja: ['p_cobrar', 'p_reportes_caja', 'p_padres', 'p_editar'],
    secretaria: ['p_estudiantes', 'p_padres', 'p_editar', 'p_matricular', 'p_cobrar'],
    coordinacion: ['p_estudiantes', 'p_matricular', 'p_cursos_periodos', 'p_calificar', 'p_asistencias', 'p_cierre_academico'],
    todos: ['p_estudiantes', 'p_padres', 'p_editar', 'p_matricular', 'p_cursos_periodos', 'p_calificar', 'p_asistencias', 'p_cierre_academico', 'p_cobrar', 'p_reportes_caja', 'p_auditoria'],
    ninguno: []
};

function aplicarPlantilla(tipo, form) {
    if (!form) return;
    const targets = PLANTILLAS_PERMISOS[tipo] || [];
    const checkboxes = form.querySelectorAll('input[type="checkbox"][data-codigo]');
    checkboxes.forEach(cb => {
        const codigo = cb.getAttribute('data-codigo');
        cb.checked = targets.includes(codigo);
    });
}
window.aplicarPlantilla = aplicarPlantilla;

function alternarModulo(checkboxModulo, modulo) {
    const contenedor = checkboxModulo.closest('.modulo-card');
    if (!contenedor) return;
    const checkboxes = contenedor.querySelectorAll('input[type="checkbox"][data-codigo]');
    checkboxes.forEach(cb => {
        cb.checked = checkboxModulo.checked;
    });
}
window.alternarModulo = alternarModulo;

document.addEventListener('DOMContentLoaded', () => {
    const rolSelect = document.getElementById('rol_nuevo');
    const bloquePermisos = document.getElementById('bloque-permisos-creacion');
    const avisoSuper = document.getElementById('aviso-superusuario');
    const avisoProfesor = document.getElementById('aviso-profesor');
    const btnCrear = document.getElementById('btn-crear-usuario');

    if (rolSelect && bloquePermisos) {
        const syncRolUi = () => {
            const rol = rolSelect.value;
            const esSuper = rol === 'director' || rol === 'hiperadmin';
            const esProf = rol === 'profesor';
            bloquePermisos.classList.toggle('d-none', esSuper || esProf);
            if (avisoSuper) avisoSuper.classList.toggle('d-none', !esSuper);
            if (avisoProfesor) avisoProfesor.classList.toggle('d-none', !esProf);
            if (esProf) {
                aplicarPlantilla('docente', rolSelect.closest('form'));
            }
            if (btnCrear) {
                if (esSuper) {
                    btnCrear.innerHTML = '<i class="bi bi-shield-fill-check"></i> Crear Superusuario';
                } else if (esProf) {
                    btnCrear.innerHTML = '<i class="bi bi-mortarboard-fill"></i> Crear Profesor';
                } else {
                    btnCrear.innerHTML = '<i class="bi bi-save"></i> Crear Asistente';
                }
            }
        };
        rolSelect.addEventListener('change', syncRolUi);
        syncRolUi();
    }
});

