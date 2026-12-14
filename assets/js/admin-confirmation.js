(function () {
    'use strict';

    document.addEventListener('DOMContentLoaded', function () {
        const modalElement = document.getElementById('actionConfirmationModal');
        if (!modalElement || !window.bootstrap) {
            return;
        }

        const titleElement = document.getElementById('actionConfirmationTitle');
        const messageElement = document.getElementById('actionConfirmationMessage');
        const confirmButton = document.getElementById('actionConfirmationSubmit');
        const modal = window.bootstrap.Modal.getOrCreateInstance(modalElement);
        const allowedVariants = ['btn-danger', 'btn-warning', 'btn-success', 'btn-primary'];
        let pendingForm = null;
        let pendingSubmitter = null;
        let confirmedForm = null;

        document.querySelectorAll('form').forEach(function (form) {
            form.addEventListener('submit', function (event) {
                if (form === confirmedForm) {
                    confirmedForm = null;
                    return;
                }

                const submitter = event.submitter || null;
                const message = (submitter && submitter.dataset.confirmMessage)
                    || form.dataset.confirmMessage;

                if (!message) {
                    return;
                }

                event.preventDefault();
                pendingForm = form;
                pendingSubmitter = submitter;
                titleElement.textContent = (submitter && submitter.dataset.confirmTitle)
                    || form.dataset.confirmTitle
                    || 'Confirm action';
                messageElement.textContent = message;
                confirmButton.textContent = (submitter && submitter.dataset.confirmButton)
                    || form.dataset.confirmButton
                    || 'Continue';

                const variant = (submitter && submitter.dataset.confirmVariant)
                    || form.dataset.confirmVariant
                    || 'btn-danger';
                confirmButton.classList.remove.apply(
                    confirmButton.classList,
                    allowedVariants
                );
                confirmButton.classList.add(
                    allowedVariants.indexOf(variant) !== -1 ? variant : 'btn-danger'
                );

                modal.show();
            });
        });

        confirmButton.addEventListener('click', function () {
            if (!pendingForm) {
                return;
            }

            const form = pendingForm;
            const submitter = pendingSubmitter;
            pendingForm = null;
            pendingSubmitter = null;
            confirmedForm = form;

            if (typeof form.requestSubmit === 'function') {
                if (submitter) {
                    form.requestSubmit(submitter);
                } else {
                    form.requestSubmit();
                }
                if (confirmedForm === form) {
                    confirmedForm = null;
                }
                return;
            }

            if (submitter && submitter.name) {
                const hiddenAction = document.createElement('input');
                hiddenAction.type = 'hidden';
                hiddenAction.name = submitter.name;
                hiddenAction.value = submitter.value;
                form.appendChild(hiddenAction);
            }
            form.submit();
        });

        modalElement.addEventListener('hidden.bs.modal', function () {
            pendingForm = null;
            pendingSubmitter = null;
        });
    });
})();
