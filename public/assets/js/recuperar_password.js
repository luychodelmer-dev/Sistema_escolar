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
