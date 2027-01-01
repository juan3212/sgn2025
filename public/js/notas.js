(function (window, document) {
    'use strict';

    const STRICT_NUMBER_REGEX = /^-?\d+([.,]\d+)?$/;
    const CONTEXT_MENU_ID = 'sgn-notas-context-menu';

    let contextMenuEl = null;
    let activeCell = null;
    let activeTable = null;
    let globalMenuListenersAttached = false;

    function parseGradeValue(raw) {
        if (raw === null || raw === undefined) {
            return NaN;
        }

        const trimmed = String(raw).trim();
        if (trimmed === '' || !STRICT_NUMBER_REGEX.test(trimmed)) {
            return NaN;
        }

        const parsed = parseFloat(trimmed.replace(',', '.'));
        return Number.isFinite(parsed) ? parsed : NaN;
    }

    function validateGradeCell(raw, options) {
        const allowNA = !options || options.allowNA !== false;
        const trimmed = raw === null || raw === undefined ? '' : String(raw).trim();

        if (trimmed === '') {
            return {
                valid: true,
                isEmpty: true,
                isNA: false,
                value: null,
                message: '',
            };
        }

        if (allowNA && trimmed.toLowerCase() === 'na') {
            return {
                valid: true,
                isEmpty: false,
                isNA: true,
                value: 0,
                message: '',
            };
        }

        const num = parseGradeValue(trimmed);
        if (Number.isFinite(num) && num >= 0.1 && num <= 10) {
            return {
                valid: true,
                isEmpty: false,
                isNA: false,
                value: num,
                message: '',
            };
        }

        return {
            valid: false,
            isEmpty: false,
            isNA: false,
            value: NaN,
            message: allowNA
                ? 'La nota debe ser un número entre 0.1 y 10 o NA'
                : 'La nota debe ser un número entre 0.1 y 10',
        };
    }

    function normalizeDisplayValue(raw) {
        const trimmed = raw === null || raw === undefined ? '' : String(raw).trim();
        if (trimmed === '') {
            return '';
        }

        if (trimmed.toLowerCase() === 'na') {
            return 'NA';
        }

        const num = parseGradeValue(trimmed);
        if (Number.isFinite(num)) {
            return String(num);
        }

        return trimmed;
    }

    function notifyCellUpdated(span, source) {
        if (!span) return;

        span.dispatchEvent(new CustomEvent('sgn:cell-updated', {
            bubbles: true,
            detail: {
                source: source || 'manual',
                cell: span,
            },
        }));
        span.dispatchEvent(new Event('input', { bubbles: true }));
    }

    function selectText(element) {
        if (element && typeof window.getSelection !== 'undefined') {
            const range = document.createRange();
            range.selectNodeContents(element);
            const selection = window.getSelection();
            selection.removeAllRanges();
            selection.addRange(range);
        }
    }

    function getNextCell(cell, direction) {
        if (!cell) return null;

        let nextCell = null;

        switch (direction) {
            case 'left':
                nextCell = cell.previousElementSibling;
                break;
            case 'up':
                nextCell = cell.parentNode && cell.parentNode.previousElementSibling
                    ? cell.parentNode.previousElementSibling.children[cell.cellIndex]
                    : null;
                break;
            case 'right':
                nextCell = cell.nextElementSibling;
                break;
            case 'down':
                nextCell = cell.parentNode && cell.parentNode.nextElementSibling
                    ? cell.parentNode.nextElementSibling.children[cell.cellIndex]
                    : null;
                break;
            default:
                return null;
        }

        return nextCell ? nextCell.querySelector('span') : null;
    }

    function resolveArrowDirection(event) {
        if (event.key === 'ArrowLeft' || event.keyCode === 37) return 'left';
        if (event.key === 'ArrowUp' || event.keyCode === 38) return 'up';
        if (event.key === 'ArrowRight' || event.keyCode === 39) return 'right';
        if (event.key === 'ArrowDown' || event.keyCode === 40) return 'down';
        return null;
    }

    function moveToCell(tableArg) {
        const table = tableArg || document.querySelector('.dataTable');
        if (!table) return;

        if (table.dataset.sgnMoveInit === 'true') return;
        table.dataset.sgnMoveInit = 'true';

        table.addEventListener('click', function (event) {
            const cell = event.target;

            if (cell && cell.tagName === 'SPAN') {
                cell.contentEditable = true;
                cell.focus();
                if (!cell.classList.contains('comentario-periodo')) {
                    selectText(cell);
                }
            }
        });

        table.addEventListener('keydown', function (event) {
            const cell = event.target;

            if (!cell || cell.tagName !== 'SPAN') {
                return;
            }

            // En comentarios de texto libre NO capturar las flechas para permitir mover el cursor
            if (cell.classList.contains('comentario-periodo')) {
                return;
            }

            const direction = resolveArrowDirection(event);
            if (!direction) {
                return;
            }

            const nextCell = getNextCell(cell.parentElement, direction);

            if (nextCell) {
                nextCell.contentEditable = true;
                nextCell.focus();
                event.preventDefault();

                if (!nextCell.classList.contains('comentario-periodo')) {
                    selectText(nextCell);
                }
            }
        });
    }

    function applyPastedTextToCell(pastedText, targetElement, tableArg) {
        const table = tableArg
            || (targetElement && targetElement.closest ? targetElement.closest('.dataTable') : null)
            || document.querySelector('.dataTable');

        if (!table || !targetElement || !pastedText) {
            return false;
        }

        const targetCell = targetElement.closest ? targetElement.closest('td') : null;
        if (!targetCell || !table.contains(targetCell)) {
            return false;
        }

        const rows = String(pastedText)
            .split(/\r\n|\n|\r/)
            .filter(function (row) {
                return row.trim() !== '';
            });

        if (rows.length === 0) {
            return false;
        }

        const cells = rows.map(function (row) {
            return row.split('\t').map(function (c) {
                return c.trim();
            });
        });

        const targetRow = targetCell.closest('tr');
        if (!targetRow || !targetRow.parentNode) {
            return false;
        }

        // Trabajar directamente con las filas del tbody para evitar desfases con thead
        const tbody = table.querySelector('tbody') || targetRow.parentNode;
        const tbodyRows = Array.from(tbody.querySelectorAll('tr'));
        const startTbodyRowIndex = tbodyRows.indexOf(targetRow);
        if (startTbodyRowIndex === -1) {
            return false;
        }

        const rowEditableSpans = Array.from(
            targetRow.querySelectorAll('.editable-cell, .comentario-periodo')
        );
        if (rowEditableSpans.length === 0) {
            return false;
        }

        const clickedSpan = targetElement.closest
            ? targetElement.closest('span.editable-cell, span.comentario-periodo')
            : null;
        let startSpanIndex = clickedSpan ? rowEditableSpans.indexOf(clickedSpan) : -1;

        const firstVal = cells[0][0] ? cells[0][0].toLowerCase() : '';
        const isFirstColGrade = firstVal === ''
            || firstVal === 'na'
            || Number.isFinite(parseGradeValue(firstVal));

        let colOffset = 0;
        // Si el usuario copió desde Excel incluyendo las columnas de Nombre y Apellido (texto al inicio)
        if (!isFirstColGrade && cells[0].length > rowEditableSpans.length) {
            colOffset = 2;
            if (startSpanIndex === -1) {
                startSpanIndex = 0;
            }
        } else if (startSpanIndex === -1) {
            startSpanIndex = 0;
        }

        let updatedCount = 0;
        for (let i = 0; i < cells.length; i++) {
            const currentRow = tbodyRows[startTbodyRowIndex + i];
            if (!currentRow) break;

            const currentSpans = Array.from(
                currentRow.querySelectorAll('.editable-cell, .comentario-periodo')
            );

            for (let j = colOffset; j < cells[i].length; j++) {
                const targetSpanIndex = startSpanIndex + (j - colOffset);
                if (targetSpanIndex >= currentSpans.length) break;

                const span = currentSpans[targetSpanIndex];
                if (span) {
                    span.textContent = cells[i][j];
                    notifyCellUpdated(span, 'paste');
                    updatedCount++;
                }
            }
        }

        return updatedCount > 0;
    }

    function processPasteEvent(event, tableArg) {
        const table = tableArg || document.querySelector('.dataTable');
        if (!table || !event || event.defaultPrevented) return;

        // Si el evento ocurrió dentro de un campo de formulario, permitir pegado nativo
        if (event.target && event.target.closest && event.target.closest('input, textarea, select')) {
            return;
        }

        // Si el evento ocurrió en un elemento contenteditable fuera de la tabla, permitir pegado nativo
        if (event.target && event.target.isContentEditable && !table.contains(event.target)) {
            return;
        }

        const targetCell = event.target && event.target.closest ? event.target.closest('td') : null;
        if (!targetCell || !table.contains(targetCell)) return;

        const clipboardData = event.clipboardData || window.clipboardData;
        const pastedText = clipboardData ? clipboardData.getData('text/plain') : '';
        if (!pastedText) return;

        // En comentarios de texto libre, permitir pegado nativo si no es bloque tabular
        if (
            event.target.closest &&
            event.target.closest('.comentario-periodo') &&
            !/[\t\r\n]/.test(pastedText)
        ) {
            return;
        }

        event.preventDefault();
        applyPastedTextToCell(pastedText, event.target, table);
    }

    function handlePaste(event, tableArg) {
        const table = tableArg || document.querySelector('.dataTable');
        if (!table) return;

        if (event && event.type === 'paste') {
            processPasteEvent(event, table);
            return;
        }

        if (table.dataset.pasteListener === 'true') return;
        table.dataset.pasteListener = 'true';

        table.addEventListener('paste', function (e) {
            processPasteEvent(e, table);
        });
    }

    function copyTextToClipboard(text) {
        if (navigator.clipboard && typeof navigator.clipboard.writeText === 'function') {
            return navigator.clipboard.writeText(text).catch(function () {
                return fallbackCopyText(text);
            });
        }

        return Promise.resolve(fallbackCopyText(text));
    }

    function fallbackCopyText(text) {
        const textarea = document.createElement('textarea');
        textarea.value = text;
        textarea.setAttribute('readonly', '');
        textarea.style.position = 'fixed';
        textarea.style.left = '-9999px';
        textarea.style.top = '0';
        document.body.appendChild(textarea);
        textarea.select();
        let copied = false;
        try {
            copied = document.execCommand('copy');
        } catch (err) {
            copied = false;
        }
        document.body.removeChild(textarea);
        return copied;
    }

    function showClipboardPermissionNotice() {
        const message = 'El navegador bloqueó el acceso al portapapeles. Usa Ctrl + V para pegar en la celda seleccionada.';
        if (window.Swal && typeof window.Swal.fire === 'function') {
            window.Swal.fire({
                title: 'Pegar desde portapapeles',
                text: message,
                icon: 'info',
            });
            return;
        }

        window.alert(message);
    }

    function hideContextMenu() {
        if (contextMenuEl) {
            contextMenuEl.style.display = 'none';
        }
        activeCell = null;
        activeTable = null;
    }

    function ensureContextMenuElement() {
        if (contextMenuEl && document.body.contains(contextMenuEl)) {
            return contextMenuEl;
        }

        const existing = document.getElementById(CONTEXT_MENU_ID);
        if (existing) {
            contextMenuEl = existing;
            return contextMenuEl;
        }

        const menu = document.createElement('div');
        menu.id = CONTEXT_MENU_ID;
        menu.setAttribute('role', 'menu');
        menu.style.position = 'fixed';
        menu.style.zIndex = '9999';
        menu.style.display = 'none';
        menu.style.minWidth = '170px';
        menu.style.backgroundColor = '#ffffff';
        menu.style.border = '1px solid #d1d5db';
        menu.style.borderRadius = '6px';
        menu.style.boxShadow = '0 10px 15px -3px rgba(0, 0, 0, 0.15), 0 4px 6px -2px rgba(0, 0, 0, 0.08)';
        menu.style.padding = '4px 0';
        menu.style.fontSize = '14px';
        menu.style.color = '#1f2937';

        const options = [
            { action: 'copy', label: 'Copiar' },
            { action: 'paste', label: 'Pegar' },
            { action: 'na', label: 'Marcar como NA' },
        ];

        options.forEach(function (opt) {
            const btn = document.createElement('button');
            btn.type = 'button';
            btn.setAttribute('role', 'menuitem');
            btn.dataset.action = opt.action;
            btn.textContent = opt.label;
            btn.style.display = 'block';
            btn.style.width = '100%';
            btn.style.textAlign = 'left';
            btn.style.padding = '8px 14px';
            btn.style.background = 'transparent';
            btn.style.border = '0';
            btn.style.cursor = 'pointer';
            btn.style.color = '#1f2937';

            btn.addEventListener('mouseenter', function () {
                btn.style.backgroundColor = '#f3f4f6';
            });
            btn.addEventListener('mouseleave', function () {
                btn.style.backgroundColor = 'transparent';
            });
            btn.addEventListener('click', function (e) {
                e.preventDefault();
                e.stopPropagation();
                handleContextMenuAction(opt.action);
            });

            menu.appendChild(btn);
        });

        document.body.appendChild(menu);
        contextMenuEl = menu;

        if (!globalMenuListenersAttached) {
            globalMenuListenersAttached = true;

            document.addEventListener('click', function (e) {
                if (contextMenuEl && contextMenuEl.style.display !== 'none' && !contextMenuEl.contains(e.target)) {
                    hideContextMenu();
                }
            });

            document.addEventListener('contextmenu', function (e) {
                if (contextMenuEl && contextMenuEl.style.display !== 'none') {
                    const isEditable = e.target && e.target.closest && e.target.closest('span.editable-cell');
                    if (!isEditable) {
                        hideContextMenu();
                    }
                }
            });

            document.addEventListener('keydown', function (e) {
                if (e.key === 'Escape') {
                    hideContextMenu();
                }
            });

            window.addEventListener('scroll', hideContextMenu, true);
            window.addEventListener('resize', hideContextMenu);
        }

        return contextMenuEl;
    }

    function handleContextMenuAction(action) {
        const cell = activeCell;
        const table = activeTable;

        hideContextMenu();

        if (!cell) return;

        if (action === 'copy') {
            const text = (cell.textContent || '').trim();
            copyTextToClipboard(text);
            return;
        }

        if (action === 'paste') {
            if (!navigator.clipboard || typeof navigator.clipboard.readText !== 'function') {
                cell.focus();
                showClipboardPermissionNotice();
                return;
            }

            navigator.clipboard.readText()
                .then(function (text) {
                    if (text !== null && text !== undefined && text !== '') {
                        applyPastedTextToCell(text, cell, table);
                    }
                })
                .catch(function () {
                    cell.focus();
                    showClipboardPermissionNotice();
                });
            return;
        }

        if (action === 'na') {
            cell.contentEditable = true;
            cell.textContent = 'NA';
            cell.focus();
            notifyCellUpdated(cell, 'contextmenu-na');
        }
    }

    function showContextMenu(event, editableCell, table) {
        const menu = ensureContextMenuElement();
        activeCell = editableCell;
        activeTable = table;

        menu.style.display = 'block';
        menu.style.left = '0px';
        menu.style.top = '0px';

        const menuWidth = menu.offsetWidth || 170;
        const menuHeight = menu.offsetHeight || 120;
        const padding = 8;

        let left = event.clientX;
        let top = event.clientY;

        if (left + menuWidth + padding > window.innerWidth) {
            left = Math.max(padding, window.innerWidth - menuWidth - padding);
        }
        if (top + menuHeight + padding > window.innerHeight) {
            top = Math.max(padding, window.innerHeight - menuHeight - padding);
        }

        menu.style.left = left + 'px';
        menu.style.top = top + 'px';
    }

    function initContextMenu(tableArg) {
        const table = tableArg || document.querySelector('.dataTable');
        if (!table) return;

        if (table.dataset.sgnContextMenuInit === 'true') return;
        table.dataset.sgnContextMenuInit = 'true';

        table.addEventListener('contextmenu', function (event) {
            const editableCell = event.target && event.target.closest
                ? event.target.closest('span.editable-cell')
                : null;

            // Solo mostrar menú personalizado sobre span.editable-cell; conservar menú nativo en comentarios y resto
            if (!editableCell || !table.contains(editableCell)) {
                hideContextMenu();
                return;
            }

            event.preventDefault();
            showContextMenu(event, editableCell, table);
        });
    }

    function initNotasTable(root) {
        const scope = root && typeof root.querySelectorAll === 'function' ? root : document;
        const tables = scope.querySelectorAll('.dataTable');
        if (!tables || tables.length === 0) return;

        tables.forEach(function (table) {
            if (!table || table.dataset.sgnNotasInit === 'true') {
                return;
            }
            table.dataset.sgnNotasInit = 'true';
            moveToCell(table);
            handlePaste(null, table);
            initContextMenu(table);
        });
    }

    window.SgnNotas = {
        parseGradeValue: parseGradeValue,
        validateGradeCell: validateGradeCell,
        normalizeDisplayValue: normalizeDisplayValue,
        notifyCellUpdated: notifyCellUpdated,
        applyPastedTextToCell: applyPastedTextToCell,
        processPasteEvent: processPasteEvent,
        moveToCell: moveToCell,
        handlePaste: handlePaste,
        initContextMenu: initContextMenu,
        initNotasTable: initNotasTable,
        hideContextMenu: hideContextMenu,
    };

    // Mantener compatibilidad global si alguna vista invoca directamente estas funciones
    window.moveToCell = moveToCell;
    window.handlePaste = handlePaste;
    window.processPasteEvent = processPasteEvent;

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', function () {
            initNotasTable();
        });
    } else {
        initNotasTable();
    }

    document.addEventListener('livewire:navigated', function () {
        initNotasTable();
    });
})(window, document);
