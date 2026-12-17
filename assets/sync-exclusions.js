/* WP Sync Exclusions — searchable multi-select pickers (WP Bridge Settings). */
(function () {
    'use strict';

    var cfg = window.omiSyncExclusions || {};
    var i18n = cfg.i18n || {};

    function selectedIds(picker) {
        var ids = {};
        picker.querySelectorAll('.omi-exclusion-picker__chip').forEach(function (chip) {
            ids[chip.getAttribute('data-id')] = true;
        });
        return ids;
    }

    function addChip(picker, item) {
        if (selectedIds(picker)[String(item.id)]) {
            return;
        }
        var chip = document.createElement('li');
        chip.className = 'omi-exclusion-picker__chip';
        chip.setAttribute('data-id', String(item.id));

        var label = document.createElement('span');
        label.textContent = item.label;

        var remove = document.createElement('button');
        remove.type = 'button';
        remove.className = 'omi-exclusion-picker__remove';
        remove.setAttribute('aria-label', i18n.remove || 'Remove');
        remove.textContent = '×';

        var input = document.createElement('input');
        input.type = 'hidden';
        input.name = picker.getAttribute('data-name') + '[]';
        input.value = String(item.id);

        chip.appendChild(label);
        chip.appendChild(remove);
        chip.appendChild(input);
        picker.querySelector('.omi-exclusion-picker__chips').appendChild(chip);
    }

    function renderResults(picker, items, message) {
        var list = picker.querySelector('.omi-exclusion-picker__results');
        list.innerHTML = '';
        var chosen = selectedIds(picker);
        var shown = 0;

        (items || []).forEach(function (item) {
            if (chosen[String(item.id)]) {
                return;
            }
            var li = document.createElement('li');
            li.setAttribute('role', 'option');
            li.tabIndex = -1;
            li.textContent = item.label;
            li.addEventListener('mousedown', function (event) {
                event.preventDefault();
                addChip(picker, item);
                list.hidden = true;
                picker.querySelector('.omi-exclusion-picker__search').value = '';
            });
            list.appendChild(li);
            shown++;
        });

        if (shown === 0) {
            var empty = document.createElement('li');
            empty.className = 'omi-exclusion-picker__empty';
            empty.textContent = message || i18n.noResults || '';
            list.appendChild(empty);
        }
        list.hidden = false;
    }

    function search(picker, query) {
        var url = cfg.ajaxUrl + '?action=' + encodeURIComponent(cfg.action)
            + '&nonce=' + encodeURIComponent(cfg.nonce)
            + '&kind=' + encodeURIComponent(picker.getAttribute('data-kind'))
            + '&q=' + encodeURIComponent(query);
        renderResults(picker, [], i18n.searching);

        return fetch(url, { credentials: 'same-origin' })
            .then(function (response) { return response.json(); })
            .then(function (json) {
                if (picker.getAttribute('data-last-query') !== query) {
                    return;
                }
                renderResults(picker, json && json.success ? json.data.items : []);
            })
            .catch(function () {
                renderResults(picker, []);
            });
    }

    function init(picker) {
        var input = picker.querySelector('.omi-exclusion-picker__search');
        var list = picker.querySelector('.omi-exclusion-picker__results');
        var timer = null;

        picker.addEventListener('click', function (event) {
            var button = event.target.closest('.omi-exclusion-picker__remove');
            if (button) {
                button.closest('.omi-exclusion-picker__chip').remove();
            }
        });

        input.addEventListener('input', function () {
            var query = input.value.trim();
            clearTimeout(timer);
            if (query.length < 1) {
                list.hidden = true;
                return;
            }
            timer = setTimeout(function () {
                picker.setAttribute('data-last-query', query);
                search(picker, query);
            }, 250);
        });

        input.addEventListener('keydown', function (event) {
            if (event.key === 'Enter') {
                event.preventDefault();
                var first = list.querySelector('li[role="option"]');
                if (first) {
                    first.dispatchEvent(new MouseEvent('mousedown', { bubbles: true, cancelable: true }));
                }
            } else if (event.key === 'Escape') {
                list.hidden = true;
            }
        });

        input.addEventListener('blur', function () {
            setTimeout(function () { list.hidden = true; }, 150);
        });
    }

    document.addEventListener('DOMContentLoaded', function () {
        document.querySelectorAll('.omi-exclusion-picker').forEach(init);
    });
})();
