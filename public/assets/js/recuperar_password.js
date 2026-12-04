/**
 * Sistema Escolar - Script de Recuperación de Contraseña
 */
document.addEventListener('DOMContentLoaded', () => {
    const setupToggle = (inputId, btnId) => {
        const input = document.getElementById(inputId);
        const btn = document.getElementById(btnId);
        if (input && btn) {
            btn.addEventListener('click', () => {
                const isPass = input.type === 'password';
                input.type = isPass ? 'text' : 'password';
                btn.textContent = isPass ? 'Ocultar' : 'Mostrar';
            });
        }
    };
    setupToggle('password', 'togglePassword');
    setupToggle('password_confirm', 'togglePasswordConfirm');

    const modeButtons = document.querySelectorAll('.search-mode-btn');
    const modeInput = document.getElementById('tipo_busqueda');
    const identInput = document.getElementById('identificador');
    const identLabel = document.getElementById('identificadorLabel');
    const identIcon = document.getElementById('identificadorIcon');

    if (modeButtons.length > 0 && modeInput && identInput) {
        modeButtons.forEach((btn) => {
            btn.addEventListener('click', () => {
                const mode = btn.dataset.mode === 'correo' ? 'correo' : 'telefono';
                modeInput.value = mode;

                modeButtons.forEach((b) => {
                    const active = b.dataset.mode === mode;
                    b.classList.toggle('btn-primary', active);
                    b.classList.toggle('btn-outline-secondary', !active);
                });

                if (mode === 'correo') {
                    identInput.type = 'email';
                    identInput.inputMode = 'email';
                    identInput.placeholder = 'usuario@colegio.edu.pe';
                    if (identLabel) identLabel.textContent = 'Correo electrónico de tu cuenta';
                    if (identIcon) identIcon.className = 'bi bi-envelope';
                } else {
                    identInput.type = 'tel';
                    identInput.inputMode = 'tel';
                    identInput.placeholder = 'Ej: 987654321';
                    if (identLabel) identLabel.textContent = 'Número de celular vinculado (9 dígitos)';
                    if (identIcon) identIcon.className = 'bi bi-phone';
                }
                identInput.focus();
            });
        });
    }

    const methodRadios = document.querySelectorAll('input[name="metodo"]');
    const subfieldBlocks = document.querySelectorAll('.recovery-subfields');
    if (methodRadios.length > 0 && subfieldBlocks.length > 0) {
        const syncSubfields = () => {
            const checked = document.querySelector('input[name="metodo"]:checked');
            const activeMethod = checked ? checked.value : '';
            subfieldBlocks.forEach((block) => {
                block.style.display = block.dataset.method === activeMethod ? 'block' : 'none';
            });
        };
        methodRadios.forEach((radio) => radio.addEventListener('change', syncSubfields));
        syncSubfields();
    }
});
