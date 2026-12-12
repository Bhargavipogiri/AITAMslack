
document.addEventListener("DOMContentLoaded", function () {
    const modalElement = document.getElementById("answerModerationModal");
    const form = document.getElementById("answerModerationForm");
    const title = document.getElementById("answerModerationTitle");
    const message = document.getElementById("answerModerationMessage");
    const answerLabel = document.getElementById("answerModerationLabel");
    const answerId = document.getElementById("answerModerationId");
    const action = document.getElementById("answerModerationAction");
    const submit = document.getElementById("answerModerationSubmit");

    const operations = {
        publish: {
            title: "Publish Answer",
            message: "Publish this pending answer?",
            submit: "Publish Answer",
            buttonClass: "btn-success"
        },
        hide: {
            title: "Hide Answer",
            message: "Hide this answer from public view?",
            submit: "Hide Answer",
            buttonClass: "btn-danger"
        },
        unhide: {
            title: "Unhide Answer",
            message: "Restore this answer to public view?",
            submit: "Unhide Answer",
            buttonClass: "btn-primary"
        }
    };

    document.querySelectorAll(".answer-moderation-trigger").forEach(function (button) {
        button.addEventListener("click", function () {
            const operation = operations[button.dataset.operation];

            if (!operation) {
                return;
            }

            title.textContent = operation.title;
            message.textContent = operation.message;
            answerLabel.textContent = button.dataset.answerLabel || "";
            answerId.value = button.dataset.answerId || "";
            action.value = button.dataset.action || "";
            submit.disabled = false;
            submit.textContent = operation.submit;
            submit.classList.remove("btn-success", "btn-danger", "btn-primary");
            submit.classList.add(operation.buttonClass);

            window.bootstrap.Modal.getOrCreateInstance(modalElement).show();
        });
    });

    form.addEventListener("submit", function () {
        submit.disabled = true;
        submit.textContent = "Processing...";
    });
});
