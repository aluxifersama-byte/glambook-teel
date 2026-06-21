document.addEventListener('DOMContentLoaded', function () {
    document.body.classList.add('is-ready');

    function setPageLocked(isLocked) {
        document.body.classList.toggle('is-ui-locked', isLocked);
    }

    function refreshLockState() {
        const hasOpenModal = Array.from(document.querySelectorAll('.modal-backdrop')).some(function (modal) {
            return !modal.hidden;
        });
        const hasOpenDrawer = document.body.classList.contains('client-menu-open');
        setPageLocked(hasOpenModal || hasOpenDrawer);
    }

    document.querySelectorAll('[data-selectable-card]').forEach(function (card) {
        card.addEventListener('click', function () {
            card.classList.toggle('is-selected');
        });

        card.addEventListener('keydown', function (event) {
            if (event.key === 'Enter' || event.key === ' ') {
                event.preventDefault();
                card.classList.toggle('is-selected');
            }
        });
    });

    const clientSidebar = document.getElementById('clientSidebar');
    const clientMenuToggle = document.querySelector('[data-client-menu-toggle]');
    const clientMenuClosers = document.querySelectorAll('[data-client-menu-close]');

    function openClientMenu() {
        document.body.classList.add('client-menu-open');
        if (clientMenuToggle) {
            clientMenuToggle.setAttribute('aria-expanded', 'true');
        }
        refreshLockState();
    }

    function closeClientMenu() {
        document.body.classList.remove('client-menu-open');
        if (clientMenuToggle) {
            clientMenuToggle.setAttribute('aria-expanded', 'false');
        }
        refreshLockState();
    }

    if (clientSidebar && clientMenuToggle) {
        clientMenuToggle.addEventListener('click', openClientMenu);
        clientMenuClosers.forEach(function (button) {
            button.addEventListener('click', closeClientMenu);
        });
    }

    document.querySelectorAll('[data-modal-open]').forEach(function (button) {
        button.addEventListener('click', function () {
            const modal = document.getElementById(button.dataset.modalOpen || '');
            if (!modal) {
                return;
            }

            modal.hidden = false;
            refreshLockState();
        });
    });

    document.querySelectorAll('[data-modal-close]').forEach(function (button) {
        button.addEventListener('click', function () {
            const modal = button.closest('.modal-backdrop');
            if (!modal) {
                return;
            }

            modal.hidden = true;
            refreshLockState();
        });
    });

    document.querySelectorAll('.modal-backdrop').forEach(function (modal) {
        new MutationObserver(refreshLockState).observe(modal, {
            attributes: true,
            attributeFilter: ['hidden']
        });

        modal.addEventListener('click', function (event) {
            if (event.target === modal && modal.dataset.staticBackdrop !== 'true') {
                modal.hidden = true;
                refreshLockState();
            }
        });
    });

    document.querySelectorAll('[data-password-toggle]').forEach(function (button) {
        const input = document.getElementById(button.dataset.passwordToggle || '');

        if (!input) {
            return;
        }

        button.dataset.boundFallback = 'true';
        button.addEventListener('click', function () {
            const shouldShow = input.type === 'password';
            input.type = shouldShow ? 'text' : 'password';
            button.setAttribute('aria-label', shouldShow ? 'Hide password' : 'Show password');
            button.classList.toggle('is-active', shouldShow);
            button.textContent = shouldShow ? 'Hide' : 'Show';
        });
    });

    document.querySelectorAll('input[name="phone_number"][maxlength="11"]').forEach(function (input) {
        input.addEventListener('input', function () {
            input.value = input.value.replace(/\D/g, '').slice(0, 11);
        });
    });

    document.addEventListener('keydown', function (event) {
        if (event.key !== 'Escape') {
            return;
        }

        const openModal = Array.from(document.querySelectorAll('.modal-backdrop')).find(function (modal) {
            return !modal.hidden && modal.dataset.staticBackdrop !== 'true';
        });

        if (openModal) {
            openModal.hidden = true;
            refreshLockState();
            return;
        }

        if (document.body.classList.contains('client-menu-open')) {
            closeClientMenu();
        }
    });

    refreshLockState();
});

document.addEventListener('click', function (event) {
    const passwordToggle = event.target.closest('[data-password-toggle]');
    if (passwordToggle && !passwordToggle.dataset.boundFallback) {
        const input = document.getElementById(passwordToggle.dataset.passwordToggle || '');
        if (input) {
            const shouldShow = input.type === 'password';
            input.type = shouldShow ? 'text' : 'password';
            passwordToggle.textContent = shouldShow ? 'Hide' : 'Show';
        }
    }
});
