(function () {
    'use strict';

    const endpoint = './answer-replies.php';
    const answerStates = new Map();

    function findAnswerItem(element) {
        return element.closest('.answer-item[data-answer-id]');
    }

    function getState(answerId) {
        if (!answerStates.has(answerId)) {
            answerStates.set(answerId, {
                replies: new Map(),
                loaded: false,
                hasMore: false,
                nextOffset: 0,
                loadingPromise: null,
            });
        }

        return answerStates.get(answerId);
    }

    function setFeedback(answerItem, message, type) {
        const feedback = answerItem.querySelector('[data-reply-feedback]');

        if (!feedback) {
            return;
        }

        feedback.textContent = message;
        feedback.className = 'reply-feedback';

        if (type) {
            feedback.classList.add('is-' + type);
        }
    }

    function setReplyCount(answerItem, count) {
        const countElement = answerItem.querySelector('[data-reply-count]');

        if (countElement) {
            countElement.textContent = String(count);
        }
    }

    function parseJson(response) {
        return response.json().catch(function () {
            throw new Error('The server returned an invalid response.');
        }).then(function (payload) {
            if (!response.ok || !payload.ok) {
                throw new Error(payload.error || 'Unable to complete the request.');
            }

            return payload;
        });
    }

    function requestReplies(formData) {
        return fetch(endpoint, {
            method: 'POST',
            headers: {
                Accept: 'application/json',
            },
            body: formData,
            credentials: 'same-origin',
        }).then(parseJson);
    }

    function initials(name) {
        const parts = String(name || 'User')
            .trim()
            .split(/\s+/)
            .filter(Boolean);

        return parts
            .slice(0, 2)
            .map(function (part) {
                return part.charAt(0).toUpperCase();
            })
            .join('') || 'U';
    }

    function formatDate(value) {
        const timestamp = String(value || '').trim().replace(' ', 'T');
        const normalizedTimestamp = /(?:Z|[+-]\d{2}:\d{2})$/i.test(timestamp)
            ? timestamp
            : timestamp + 'Z';
        const date = new Date(normalizedTimestamp);

        if (Number.isNaN(date.getTime())) {
            return 'Unknown';
        }

        return new Intl.DateTimeFormat(undefined, {
            dateStyle: 'medium',
            timeStyle: 'short',
        }).format(date);
    }

    function createElement(tagName, className, text) {
        const element = document.createElement(tagName);

        if (className) {
            element.className = className;
        }

        if (text !== undefined) {
            element.textContent = text;
        }

        return element;
    }

    function csrfToken(answerItem) {
        const form = answerItem.querySelector('[data-reply-form]');
        const input = form
            ? form.querySelector('input[name="csrf_token"]')
            : null;

        return input ? input.value : '';
    }

    function createSubmissionToken() {
        if (
            !window.crypto
            || typeof window.crypto.getRandomValues !== 'function'
        ) {
            throw new Error('Secure reply submission is unavailable in this browser.');
        }

        const bytes = new Uint8Array(32);
        window.crypto.getRandomValues(bytes);

        return Array.from(bytes, function (byte) {
            return byte.toString(16).padStart(2, '0');
        }).join('');
    }

    function updateSubmissionToken(answerItem, token) {
        if (typeof token !== 'string' || !/^[a-f0-9]{64}$/i.test(token)) {
            return;
        }

        answerItem.querySelectorAll(
            '[data-reply-form], [data-reply-nested-form]'
        ).forEach(function (form) {
            const input = form.querySelector('input[name="submission_token"]');
            if (input) {
                input.value = token;
                input.defaultValue = token;
            }
        });
    }

    function buildTree(replies) {
        const roots = [];
        const map = new Map();

        replies.forEach(function (reply) {
            map.set(String(reply.id), {
                data: reply,
                children: [],
            });
        });

        map.forEach(function (node, id) {
            const parentId = node.data.parent_id;

            if (
                parentId !== null
                && parentId !== ''
                && map.has(String(parentId))
            ) {
                map.get(String(parentId)).children.push(node);
            } else {
                roots.push(node);
            }
        });

        return roots;
    }

    function buildReplyNode(reply, answerItem, state) {
        const isDeleted = reply.deleted_at !== null
            && reply.deleted_at !== '';
        const node = createElement(
            'article',
            'reply-node' + (isDeleted ? ' is-deleted' : '')
        );
        node.dataset.replyId = String(reply.id);

        const avatar = createElement(
            'div',
            'reply-avatar',
            isDeleted ? '×' : initials(reply.author_name)
        );
        avatar.setAttribute('aria-hidden', 'true');

        const body = createElement('div', 'reply-body');
        const header = createElement('div', 'reply-header');
        const author = createElement(
            'span',
            'reply-author',
            isDeleted ? 'Deleted reply' : (reply.author_name || 'User')
        );
        const role = createElement(
            'span',
            'reply-role',
            isDeleted ? '' : (reply.author_role || 'User')
        );
        const date = createElement(
            'span',
            'reply-date',
            formatDate(reply.created_at)
        );

        header.append(author, role, date);
        body.appendChild(header);

        const children = createElement('div', 'reply-children');
        children.id = 'reply-children-' + String(reply.id);
        children.hidden = true;
        const childNodes = state.childrenByParent
            ? state.childrenByParent.get(String(reply.id)) || []
            : [];

        const content = createElement(
            'p',
            'reply-content',
            isDeleted
                ? 'This reply was deleted.'
                : (reply.content || '')
        );
        body.appendChild(content);

        if (!isDeleted) {
            const actions = createElement('div', 'reply-actions');
            const hasMainForm = Boolean(
                answerItem.querySelector('[data-reply-form]')
            );

            if (hasMainForm) {
                const replyAction = createElement(
                    'button',
                    'reply-action',
                    'Reply'
                );
                replyAction.type = 'button';
                replyAction.dataset.replyAction = 'reply';
                replyAction.dataset.replyId = String(reply.id);
                actions.appendChild(replyAction);
            }

            const reportAction = createElement(
                'button',
                'reply-action danger',
                'Report'
            );
            reportAction.type = 'button';
            reportAction.dataset.reportContent = 'reply';
            reportAction.dataset.reportId = String(reply.id);
            actions.appendChild(reportAction);

            if (reply.can_manage) {
                const editAction = createElement(
                    'button',
                    'reply-action',
                    'Edit'
                );
                editAction.type = 'button';
                editAction.dataset.replyAction = 'edit';
                editAction.dataset.replyId = String(reply.id);

                const deleteAction = createElement(
                    'button',
                    'reply-action danger',
                    'Delete'
                );
                deleteAction.type = 'button';
                deleteAction.dataset.replyAction = 'delete';
                deleteAction.dataset.replyId = String(reply.id);

                actions.append(editAction, deleteAction);
            }

            if (childNodes.length > 0) {
                const childrenToggle = createElement(
                    'button',
                    'reply-action reply-children-toggle'
                );
                childrenToggle.type = 'button';
                childrenToggle.dataset.replyChildrenToggle = 'true';
                childrenToggle.dataset.replyId = String(reply.id);
                childrenToggle.setAttribute('aria-expanded', 'false');
                childrenToggle.setAttribute('aria-controls', children.id);
                childrenToggle.append(
                    document.createTextNode('Reply (' + childNodes.length + ') '),
                    createElement('span', 'reply-child-caret', 'v')
                );
                actions.appendChild(childrenToggle);
            }

            if (actions.childNodes.length > 0) {
                body.appendChild(actions);
            }
        }

        node.append(avatar, body);

        childNodes.forEach(function (child) {
            children.appendChild(
                buildReplyNode(child.data, answerItem, state)
            );
        });

        if (children.childNodes.length > 0) {
            node.appendChild(children);
        }

        return node;
    }

    function renderReplies(answerItem) {
        const answerId = answerItem.dataset.answerId;
        const state = getState(answerId);
        const list = answerItem.querySelector('[data-reply-list]');

        if (!list) {
            return;
        }

        const replies = Array.from(state.replies.values());
        const tree = buildTree(replies);
        state.childrenByParent = new Map();

        replies.forEach(function (reply) {
            if (reply.parent_id !== null && reply.parent_id !== '') {
                const parentKey = String(reply.parent_id);
                const children = state.childrenByParent.get(parentKey) || [];
                children.push({ data: reply });
                state.childrenByParent.set(parentKey, children);
            }
        });

        list.replaceChildren();

        tree.forEach(function (root) {
            list.appendChild(
                buildReplyNode(root.data, answerItem, state)
            );
        });

        if (state.hasMore) {
            const loadMore = createElement(
                'button',
                'reply-load-more',
                'Load more replies'
            );
            loadMore.type = 'button';
            loadMore.dataset.replyLoadMore = 'true';
            list.appendChild(loadMore);
        }
    }

    function loadReplies(answerItem, offset, loadAll) {
        const answerId = answerItem.dataset.answerId;
        const state = getState(answerId);
        const loading = answerItem.querySelector('[data-reply-loading]');
        const requestOffset = offset || 0;

        if (state.loadingPromise) {
            return state.loadingPromise;
        }

        if (loading) {
            loading.hidden = false;
        }

        function loadPage(pageOffset) {
            const url = endpoint +
                '?action=list&answer_id=' + encodeURIComponent(answerId) +
                '&limit=50&offset=' + encodeURIComponent(String(pageOffset));

            return fetch(url, {
                headers: {
                    Accept: 'application/json',
                },
                credentials: 'same-origin',
            }).then(parseJson).then(function (payload) {
                payload.replies.forEach(function (reply) {
                    state.replies.set(String(reply.id), reply);
                });

                state.loaded = true;
                state.hasMore = Boolean(payload.has_more);
                state.nextOffset = Number(payload.next_offset || 0);
                setReplyCount(answerItem, payload.reply_count);
                renderReplies(answerItem);

                if (loadAll && state.hasMore) {
                    return loadPage(state.nextOffset);
                }
            });
        }

        const loadingPromise = loadPage(requestOffset)
            .then(function () {
                setFeedback(answerItem, '', '');
            })
            .catch(function (error) {
                setFeedback(answerItem, error.message, 'error');
            })
            .finally(function () {
                state.loadingPromise = null;
                if (loading) {
                    loading.hidden = true;
                }
            });
        state.loadingPromise = loadingPromise;

        return loadingPromise;
    }

    function getMainForm(answerItem) {
        return answerItem.querySelector('[data-reply-form]');
    }

    function createNestedForm(answerItem, parentId) {
        const mainForm = getMainForm(answerItem);

        if (!mainForm) {
            return null;
        }

        const existing = answerItem.querySelector('[data-reply-nested-form]');

        if (existing) {
            existing.remove();
        }

        const form = createElement('form', 'reply-nested-form');
        form.method = 'POST';
        form.action = endpoint;
        form.dataset.replyNestedForm = 'true';

        const csrf = createElement('input');
        csrf.type = 'hidden';
        csrf.name = 'csrf_token';
        csrf.value = csrfToken(answerItem);

        const action = createElement('input');
        action.type = 'hidden';
        action.name = 'action';
        action.value = 'create';

        const answer = createElement('input');
        answer.type = 'hidden';
        answer.name = 'answer_id';
        answer.value = answerItem.dataset.answerId;

        const submission = createElement('input');
        submission.type = 'hidden';
        submission.name = 'submission_token';
        try {
            submission.value = createSubmissionToken();
        } catch (error) {
            setFeedback(answerItem, error.message, 'error');
            return null;
        }

        const parent = createElement('input');
        parent.type = 'hidden';
        parent.name = 'parent_id';
        parent.value = String(parentId);

        const textarea = createElement('textarea');
        textarea.name = 'content';
        textarea.maxLength = 2000;
        textarea.rows = 3;
        textarea.placeholder = 'Write a reply...';
        textarea.required = true;

        const submit = createElement('button', '', 'Submit Reply');
        submit.type = 'submit';

        const cancel = createElement('button', '', 'Cancel');
        cancel.type = 'button';
        cancel.dataset.replyCancel = 'true';

        form.append(
            csrf,
            action,
            answer,
            submission,
            parent,
            textarea,
            submit,
            cancel
        );

        const replyNode = answerItem.querySelector(
            '[data-reply-id="' + parentId + '"]'
        );

        if (replyNode) {
            replyNode.querySelector('.reply-body').appendChild(form);
            textarea.focus();
        }

        return form;
    }

    function createEditForm(answerItem, reply) {
        const replyNode = answerItem.querySelector(
            '[data-reply-id="' + reply.id + '"]'
        );

        if (!replyNode) {
            return null;
        }

        const existing = answerItem.querySelector('[data-reply-edit-form]');

        if (existing) {
            existing.remove();
        }

        const content = replyNode.querySelector('.reply-content');
        const form = createElement('form', 'reply-edit-form');
        form.method = 'POST';
        form.action = endpoint;
        form.dataset.replyEditForm = 'true';

        const fields = [
            ['csrf_token', csrfToken(answerItem)],
            ['action', 'edit'],
            ['answer_id', answerItem.dataset.answerId],
            ['reply_id', String(reply.id)],
        ];

        fields.forEach(function (field) {
            const input = createElement('input');
            input.type = 'hidden';
            input.name = field[0];
            input.value = field[1];
            form.appendChild(input);
        });

        const textarea = createElement('textarea');
        textarea.name = 'content';
        textarea.maxLength = 2000;
        textarea.rows = 3;
        textarea.value = reply.content || '';
        textarea.required = true;

        const submit = createElement('button', '', 'Save');
        submit.type = 'submit';

        const cancel = createElement('button', '', 'Cancel');
        cancel.type = 'button';
        cancel.dataset.replyCancel = 'true';

        form.append(textarea, submit, cancel);
        content.replaceWith(form);
        textarea.focus();

        return form;
    }

    function submitReplyForm(form, answerItem) {
        if (
            form.dataset.submitting === 'true'
            || answerItem.dataset.replySubmitting === 'true'
        ) {
            return;
        }

        const formData = new FormData(form);
        const action = formData.get('action');
        const answerId = answerItem.dataset.answerId;
        const state = getState(answerId);
        const controls = Array.from(
            form.querySelectorAll('button, textarea, input:not([type="hidden"])')
        );
        const controlStates = controls.map(function (control) {
            return {
                control: control,
                disabled: control.disabled,
            };
        });
        const submitButtons = controls.filter(function (control) {
            return control.matches('button[type="submit"]');
        });
        const originalButtonLabels = submitButtons.map(function (button) {
            return button.textContent;
        });

        form.dataset.submitting = 'true';
        answerItem.dataset.replySubmitting = 'true';
        form.setAttribute('aria-busy', 'true');
        controls.forEach(function (control) {
            control.disabled = true;
        });
        submitButtons.forEach(function (button) {
            button.textContent = 'Validating and submitting...';
        });
        setFeedback(answerItem, 'Validating and submitting...');

        requestReplies(formData).then(function (payload) {
            const reply = payload.reply;

            if (action === 'create' && (!reply || payload.status !== 'APPROVED')) {
                throw new Error('The server did not confirm that your reply was saved.');
            }

            if (payload.status === 'APPROVED' && reply) {
                state.replies.set(String(reply.id), reply);
            } else if (action === 'edit' && reply) {
                state.replies.delete(String(reply.id));
            }

            setReplyCount(answerItem, payload.reply_count);
            renderReplies(answerItem);
            setFeedback(answerItem, payload.message, 'success');

            if (action === 'create') {
                form.reset();
                updateSubmissionToken(
                    answerItem,
                    payload.next_submission_token
                );
            }

            if (form.dataset.replyNestedForm === 'true') {
                form.remove();
            }
        }).catch(function (error) {
            const message = error instanceof TypeError
                ? 'Unable to submit your reply right now. Your text is preserved; please try again.'
                : error.message;
            setFeedback(answerItem, message, 'error');
        }).finally(function () {
            delete form.dataset.submitting;
            delete answerItem.dataset.replySubmitting;
            form.removeAttribute('aria-busy');
            controlStates.forEach(function (state) {
                state.control.disabled = state.disabled;
            });
            submitButtons.forEach(function (button, index) {
                button.textContent = originalButtonLabels[index];
            });
        });
    }

    function deleteReply(answerItem, replyId) {
        const mainForm = getMainForm(answerItem);

        if (
            !mainForm
            || !window.confirm(
                'Delete this reply and its nested replies? They will be hidden but preserved.'
            )
        ) {
            return;
        }

        const formData = new FormData();
        formData.set('action', 'delete');
        formData.set('answer_id', answerItem.dataset.answerId);
        formData.set('reply_id', String(replyId));
        formData.set('csrf_token', csrfToken(answerItem));

        requestReplies(formData).then(function (payload) {
            const state = getState(answerItem.dataset.answerId);
            const idsToRemove = new Set([String(replyId)]);
            const replyNode = answerItem.querySelector(
                '[data-reply-id="' + replyId + '"]'
            );

            if (replyNode) {
                replyNode.querySelectorAll('[data-reply-id]').forEach(
                    function (childNode) {
                        idsToRemove.add(String(childNode.dataset.replyId));
                    }
                );
            }

            idsToRemove.forEach(function (id) {
                state.replies.delete(id);
            });

            setReplyCount(answerItem, payload.reply_count);
            renderReplies(answerItem);
            setFeedback(answerItem, payload.message, 'success');
        }).catch(function (error) {
            setFeedback(answerItem, error.message, 'error');
        });
    }

    function handleAnswerClick(event) {
        const answerItem = findAnswerItem(event.target);

        if (!answerItem) {
            return;
        }

        const toggle = event.target.closest('[data-action="toggle-replies"]');

        if (toggle) {
            const thread = answerItem.querySelector('[data-reply-thread]');
            const shouldOpen = thread.hidden;
            thread.hidden = !shouldOpen;
            toggle.setAttribute('aria-expanded', String(shouldOpen));
            toggle.setAttribute(
                'aria-label',
                shouldOpen ? 'Hide replies' : 'Show replies'
            );

            if (shouldOpen) {
                const state = getState(answerItem.dataset.answerId);

                if (!state.loaded || state.hasMore) {
                    loadReplies(
                        answerItem,
                        state.loaded ? state.nextOffset : 0,
                        true
                    );
                }
            }

            return;
        }

        const childrenToggle = event.target.closest(
            '[data-reply-children-toggle]'
        );

        if (childrenToggle) {
            const replyNode = answerItem.querySelector(
                '[data-reply-id="' + childrenToggle.dataset.replyId + '"]'
            );
            const children = replyNode
                ? replyNode.querySelector('.reply-children')
                : null;

            if (children) {
                const shouldOpen = children.hidden;
                children.hidden = !shouldOpen;
                childrenToggle.setAttribute(
                    'aria-expanded',
                    String(shouldOpen)
                );
                const caret = childrenToggle.querySelector(
                    '.reply-child-caret'
                );
                if (caret) {
                    caret.textContent = shouldOpen ? '^' : 'v';
                }
            }
            return;
        }

        const loadMore = event.target.closest('[data-reply-load-more]');

        if (loadMore) {
            const state = getState(answerItem.dataset.answerId);
            loadMore.disabled = true;
            loadReplies(answerItem, state.nextOffset, false).finally(function () {
                loadMore.disabled = false;
            });
            return;
        }

        const action = event.target.closest('[data-reply-action]');

        if (!action) {
            return;
        }

        const replyId = action.dataset.replyId;
        const state = getState(answerItem.dataset.answerId);
        const reply = state.replies.get(String(replyId));

        if (!reply) {
            return;
        }

        if (action.dataset.replyAction === 'reply') {
            createNestedForm(answerItem, replyId);
        } else if (action.dataset.replyAction === 'edit') {
            createEditForm(answerItem, reply);
        } else if (action.dataset.replyAction === 'delete') {
            deleteReply(answerItem, replyId);
        }
    }

    function handleAnswerSubmit(event) {
        const answerItem = findAnswerItem(event.target);

        if (!answerItem) {
            return;
        }

        if (
            event.target.matches('[data-reply-form]')
            || event.target.matches('[data-reply-nested-form]')
            || event.target.matches('[data-reply-edit-form]')
        ) {
            event.preventDefault();
            submitReplyForm(event.target, answerItem);
        }
    }

    function handleAnswerCancel(event) {
        const answerItem = findAnswerItem(event.target);

        if (!answerItem || !event.target.matches('[data-reply-cancel]')) {
            return;
        }

        const form = event.target.closest('form');

        if (form) {
            form.remove();
            renderReplies(answerItem);
        }
    }

    document.addEventListener('click', function (event) {
        handleAnswerClick(event);
        handleAnswerCancel(event);
    });

    document.addEventListener('submit', handleAnswerSubmit);
}());
