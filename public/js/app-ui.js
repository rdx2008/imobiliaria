/*
 * Comportamentos de interface sem scripts inline (a CSP bloqueia scripts inline).
 * - form[data-confirm]: pede confirmação antes de enviar.
 * - select[data-autosubmit-confirm]: troca de papel com confirmação; desfaz se cancelar.
 * - [data-kanban]: arrastar cartão de lead para outra etapa (POST com token CSRF).
 */
(function () {
    'use strict';

    document.addEventListener('submit', function (event) {
        var form = event.target;
        var message = form.getAttribute('data-confirm');

        if (message && !window.confirm(message)) {
            event.preventDefault();
        }
    }, true);

    document.querySelectorAll('select[data-autosubmit-confirm]').forEach(function (select) {
        var original = select.value;

        select.addEventListener('change', function () {
            var label = select.options[select.selectedIndex].text;
            var message = select.getAttribute('data-autosubmit-confirm').replace(':role', label);

            if (window.confirm(message)) {
                select.form.submit();
            } else {
                select.value = original;
            }
        });
    });

    // Atualização automática de painéis: busca o miolo da página no mesmo domínio e substitui.
    document.querySelectorAll('[data-autorefresh]').forEach(function (box) {
        var url = box.getAttribute('data-autorefresh');
        var seconds = Math.max(10, parseInt(box.getAttribute('data-interval') || '30', 10));

        // Só aceita caminhos do próprio painel.
        if (url.indexOf(window.location.origin + '/') !== 0) {
            return;
        }

        window.setInterval(function () {
            if (document.hidden) {
                return;
            }

            fetch(url, { credentials: 'same-origin', headers: { 'Accept': 'text/html' } })
                .then(function (response) {
                    if (response.redirected || !response.ok) {
                        throw new Error('sessão encerrada');
                    }
                    return response.text();
                })
                .then(function (html) { box.innerHTML = html; })
                .catch(function () { /* mantém o conteúdo atual */ });
        }, seconds * 1000);
    });

    var board = document.querySelector('[data-kanban]');

    if (!board) {
        return;
    }

    var token = document.querySelector('meta[name="csrf-token"]');
    var dragged = null;
    var origin = null;

    function updateCounts() {
        board.querySelectorAll('.kanban-column').forEach(function (column) {
            column.querySelector('[data-count]').textContent = column.querySelectorAll('.kanban-card').length;
        });
    }

    board.addEventListener('dragstart', function (event) {
        var card = event.target.closest('.kanban-card');

        if (!card || card.getAttribute('draggable') !== 'true') {
            event.preventDefault();
            return;
        }

        dragged = card;
        origin = card.closest('[data-cards]');
        card.classList.add('is-dragging');
        event.dataTransfer.effectAllowed = 'move';
    });

    board.addEventListener('dragend', function () {
        if (dragged) {
            dragged.classList.remove('is-dragging');
        }
        board.querySelectorAll('.is-drop-target').forEach(function (c) { c.classList.remove('is-drop-target'); });
    });

    board.addEventListener('dragover', function (event) {
        var column = event.target.closest('.kanban-column');

        if (dragged && column && column.getAttribute('data-droppable') === 'true') {
            event.preventDefault();
            column.classList.add('is-drop-target');
        }
    });

    board.addEventListener('dragleave', function (event) {
        var column = event.target.closest('.kanban-column');

        if (column && !column.contains(event.relatedTarget)) {
            column.classList.remove('is-drop-target');
        }
    });

    board.addEventListener('drop', function (event) {
        var column = event.target.closest('.kanban-column');

        if (!dragged || !column || column.getAttribute('data-droppable') !== 'true') {
            return;
        }

        event.preventDefault();
        column.classList.remove('is-drop-target');

        var target = column.querySelector('[data-cards]');

        if (target === origin) {
            return;
        }

        var card = dragged;
        var previous = origin;
        target.prepend(card);
        updateCounts();

        var body = new FormData();
        body.append('stage', column.getAttribute('data-stage'));

        fetch(card.getAttribute('data-move-url'), {
            method: 'POST',
            headers: { 'Accept': 'application/json', 'X-CSRF-TOKEN': token ? token.content : '' },
            credentials: 'same-origin',
            body: body
        }).then(function (response) {
            if (!response.ok) {
                return response.json().catch(function () { return {}; }).then(function (data) {
                    var errors = data.errors ? Object.values(data.errors)[0] : null;
                    throw new Error(errors ? errors[0] : (data.message || 'Não foi possível mover o lead.'));
                });
            }
            return response.json();
        }).then(function (data) {
            if (data.status === 'won' || data.status === 'lost') {
                card.setAttribute('draggable', 'false');
            }
        }).catch(function (error) {
            previous.prepend(card);
            updateCounts();
            window.alert(error.message);
        });
    });
})();
