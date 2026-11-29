document.addEventListener('DOMContentLoaded', function () {
    const journal = document.querySelector('.journal-app');
    if (!journal) {
        return;
    }

    const csrfToken = journal.querySelector('.journal-csrf-token input[name="csrf_token"]').value;
    let activeCell = null;
    let activePopover = null;

    function popoverElement(cell, selector) {
        const popover = activeCell === cell && activePopover
            ? activePopover
            : cell.querySelector('.journal-popover');
        return popover ? popover.querySelector(selector) : null;
    }

    function showCellMessage(cell, message, isError) {
        const messageElement = popoverElement(cell, '.journal-cell-message');
        messageElement.textContent = message;
        messageElement.classList.toggle('is-error', Boolean(isError));
        messageElement.hidden = false;
    }

    function showJournalToast(message, type) {
        let stack = document.querySelector('.journal-toast-stack');
        if (!stack) {
            stack = document.createElement('div');
            stack.className = 'journal-toast-stack';
            stack.setAttribute('role', 'status');
            stack.setAttribute('aria-live', 'polite');
            stack.setAttribute('aria-atomic', 'false');
            document.body.appendChild(stack);
        }

        while (stack.children.length >= 3) {
            stack.firstElementChild.remove();
        }

        const toast = document.createElement('div');
        toast.className = `journal-toast is-${type}`;
        toast.textContent = message;
        stack.appendChild(toast);

        window.setTimeout(function () {
            toast.classList.add('is-leaving');
            window.setTimeout(function () {
                toast.remove();
            }, 180);
        }, 3500);
    }

    function updateCellDisplay(cell, gradeValue, attendanceStatus) {
        cell.dataset.gradeValue = gradeValue || '';
        cell.dataset.attendanceStatus = attendanceStatus;

        const valueElement = cell.querySelector('.journal-cell-value');
        const attendanceElement = cell.querySelector('.journal-cell-attendance');
        const shownValue = gradeValue || (attendanceStatus === 'absent' ? 'Н' : attendanceStatus === 'late' ? 'О' : '+');
        valueElement.replaceChildren();
        if (gradeValue) {
            gradeValue.split('/').forEach(function (part) {
                const gradePart = document.createElement('span');
                gradePart.className = `grade-part grade-part-${part}`;
                gradePart.textContent = part;
                valueElement.appendChild(gradePart);
            });
        } else {
            valueElement.textContent = shownValue;
        }
        valueElement.classList.toggle('is-empty', !gradeValue && attendanceStatus === 'present');
        valueElement.classList.toggle('is-absent', !gradeValue && attendanceStatus === 'absent');
        valueElement.classList.toggle('is-late', !gradeValue && attendanceStatus === 'late');
        attendanceElement.textContent = gradeValue && attendanceStatus === 'absent'
            ? 'Н'
            : gradeValue && attendanceStatus === 'late' ? 'О' : '';
        attendanceElement.classList.toggle('is-absent', gradeValue !== '' && attendanceStatus === 'absent');
        attendanceElement.classList.toggle('is-late', gradeValue !== '' && attendanceStatus === 'late');

        const warning = popoverElement(cell, '.journal-warning');
        warning.hidden = attendanceStatus !== 'absent';

        const extra = popoverElement(cell, '.journal-extra');
        extra.hidden = !gradeValue;
        if (gradeValue) {
            const column = cell.closest('tr').cells[cell.closest('td').cellIndex];
            const typeSelect = column.querySelector('.column-grade-type');
            const metaType = extra.querySelector('.grade-meta-type');
            const metaWeight = extra.querySelector('.grade-meta-weight');
            if (typeSelect && metaType && !cell.dataset.gradeTypeId) {
                metaType.value = typeSelect.value;
            }
            if (metaType) {
                cell.dataset.gradeTypeId = metaType.value;
            }
            if (metaWeight) {
                cell.dataset.gradeWeightId = metaWeight.value;
            }
        }
    }

    function updateAverage(cell, average) {
        const averageElement = cell.closest('tr').querySelector('.student-average');
        if (averageElement) {
            averageElement.textContent = average === null || average === undefined ? 'н/д' : String(average);
        }
    }

    async function sendAction(cell, action, values) {
        const messageElement = popoverElement(cell, '.journal-cell-message');
        const warning = popoverElement(cell, '.journal-warning');
        const previousTypeId = cell.dataset.gradeTypeId;
        const previousWeightId = cell.dataset.gradeWeightId;
        const payload = new FormData();
        const controls = Array.from(cell.querySelectorAll('button, select'));
        if (activeCell === cell && activePopover) {
            controls.push(...activePopover.querySelectorAll('button, select'));
        }
        controls.forEach(control => {
            control.disabled = true;
        });
        payload.append('csrf_token', csrfToken);
        payload.append('action', action);
        payload.append('class_id', journal.dataset.classId);
        payload.append('subject_id', journal.dataset.subjectId);
        payload.append('period_id', journal.dataset.periodId);
        payload.append('student_id', cell.dataset.studentId);
        payload.append('lesson_date', cell.dataset.lessonDate);

        Object.entries(values).forEach(([key, value]) => payload.append(key, value));
        messageElement.hidden = true;

        try {
            const response = await fetch(window.location.href, {
                method: 'POST',
                headers: {
                    'Accept': 'application/json',
                    'X-Requested-With': 'XMLHttpRequest'
                },
                body: payload,
                credentials: 'same-origin'
            });
            let result;
            try {
                result = await response.json();
            } catch (error) {
                throw new Error('Сервер вернул некорректный ответ. Обновите страницу и повторите действие.');
            }

            if (!response.ok || !result.ok) {
                restoreGradeMeta(cell, previousTypeId, previousWeightId);
                showCellMessage(cell, result.message || 'Не удалось сохранить изменения.', true);
                return false;
            }

            updateCellDisplay(cell, result.new_value || '', result.attendance_status || 'present');
            if (Array.isArray(result.grade_list)) {
                cell.dataset.gradeList = JSON.stringify(result.grade_list);
                const joinedValue = result.grade_list.map(grade => grade.grade_value).join('/');
                cell.dataset.gradeValue = result.grade_list.length ? String(result.grade_list[0].grade_value) : '';
                const valueElement = cell.querySelector('.journal-cell-value');
                valueElement.replaceChildren();
                if (joinedValue) {
                    result.grade_list.forEach(function (grade) {
                        const gradePart = document.createElement('span');
                        gradePart.className = `grade-part grade-part-${grade.grade_value}`;
                        gradePart.textContent = grade.grade_value;
                        valueElement.appendChild(gradePart);
                    });
                } else {
                    valueElement.textContent = result.attendance_status === 'absent'
                        ? 'Н'
                        : result.attendance_status === 'late' ? 'О' : '+';
                }
                valueElement.classList.toggle('is-empty', !joinedValue && result.attendance_status === 'present');
                valueElement.classList.toggle('is-absent', !joinedValue && result.attendance_status === 'absent');
                valueElement.classList.toggle('is-late', !joinedValue && result.attendance_status === 'late');
                refreshGradeListInPopover(cell, result.grade_list);
            }
            updateAverage(cell, result.average);
            if (Object.prototype.hasOwnProperty.call(result, 'grade_type_id')) {
                cell.dataset.gradeTypeId = result.grade_type_id || '';
                const metaType = popoverElement(cell, '.grade-meta-type');
                if (metaType && result.grade_type_id) {
                    metaType.value = String(result.grade_type_id);
                }
            }
            if (Object.prototype.hasOwnProperty.call(result, 'grade_weight_id')) {
                cell.dataset.gradeWeightId = result.grade_weight_id || '';
                const metaWeight = popoverElement(cell, '.grade-meta-weight');
                if (metaWeight) {
                    metaWeight.value = result.grade_weight_id ? String(result.grade_weight_id) : '';
                }
            }
            showCellMessage(cell, result.message || 'Изменения сохранены.', false);
            warning.hidden = result.attendance_status !== 'absent';
            return true;
        } catch (error) {
            restoreGradeMeta(cell, previousTypeId, previousWeightId);
            showCellMessage(cell, error.message || 'Ошибка соединения. Изменения не сохранены.', true);
            return false;
        } finally {
            controls.forEach(control => {
                control.disabled = false;
            });
        }
    }

    function restoreGradeMeta(cell, typeId, weightId) {
        const metaType = popoverElement(cell, '.grade-meta-type');
        const metaWeight = popoverElement(cell, '.grade-meta-weight');
        if (metaType && typeId) {
            metaType.value = String(typeId);
        }
        if (metaWeight) {
            metaWeight.value = weightId ? String(weightId) : '';
        }
    }

    function refreshGradeListInPopover(cell, gradeList) {
        const popover = popoverElement(cell, '.journal-grade-list');
        let list = popover;
        if (!list) {
            const gradeGroups = activeCell === cell && activePopover
                ? activePopover
                : cell.querySelector('.journal-popover');
            list = gradeGroups.querySelector('.journal-grade-list');
        }
        if (!list && gradeList.length) {
            const gradeGroups = activeCell === cell && activePopover
                ? activePopover
                : cell.querySelector('.journal-popover');
            list = document.createElement('div');
            list.className = 'journal-grade-list';
            list.setAttribute('aria-label', 'Оценки за дату');
            const actionGroup = gradeGroups.querySelector('.journal-action-group');
            actionGroup.after(list);
        }
        if (!list) {
            return;
        }
        list.replaceChildren();
        gradeList.forEach(grade => {
            const item = document.createElement('span');
            item.className = 'journal-grade-item';
            const value = document.createElement('strong');
            value.textContent = grade.grade_value;
            const deleteButton = document.createElement('button');
            deleteButton.type = 'button';
            deleteButton.className = 'journal-grade-delete';
            deleteButton.dataset.gradeId = String(grade.id);
            deleteButton.title = 'Удалить эту оценку';
            deleteButton.setAttribute('aria-label', `Удалить оценку ${grade.grade_value}`);
            deleteButton.textContent = '×';
            item.append(value, deleteButton);
            list.appendChild(item);
        });
        list.hidden = gradeList.length === 0;
    }

    function closePopovers(exceptCell) {
        journal.querySelectorAll('.journal-cell.is-open').forEach(cell => {
            if (cell === exceptCell) {
                return;
            }
            cell.classList.remove('is-open');
            cell.querySelector('.journal-cell-trigger').setAttribute('aria-expanded', 'false');
            const popover = activeCell === cell ? activePopover : cell.querySelector('.journal-popover');
            popover.hidden = true;
            popover.removeAttribute('style');
            cell.appendChild(popover);
            if (activeCell === cell) {
                activePopover = null;
            }
        });
        activeCell = exceptCell || null;
    }

    function positionPopover(cell) {
        const trigger = cell.querySelector('.journal-cell-trigger');
        const popover = activeCell === cell ? activePopover : cell.querySelector('.journal-popover');
        if (popover.parentElement !== document.body) {
            document.body.appendChild(popover);
        }

        const triggerRect = trigger.getBoundingClientRect();
        const popoverRect = popover.getBoundingClientRect();
        const margin = 12;
        const spaceBelow = window.innerHeight - triggerRect.bottom;
        const spaceAbove = triggerRect.top;
        let top = triggerRect.bottom + 8;

        if (spaceBelow < popoverRect.height + margin && spaceAbove > spaceBelow) {
            top = triggerRect.top - popoverRect.height - 8;
        }
        top = Math.max(margin, Math.min(top, window.innerHeight - popoverRect.height - margin));

        const left = Math.max(
            margin,
            Math.min(
                triggerRect.left + triggerRect.width / 2 - popoverRect.width / 2,
                window.innerWidth - popoverRect.width - margin
            )
        );
        popover.style.top = top + 'px';
        popover.style.left = left + 'px';
    }

    function openPopover(cell, toggle) {
        if (activeCell === cell && toggle !== false) {
            closePopovers(null);
            return;
        }
        let popover = activeCell === cell && activePopover
            ? activePopover
            : cell.querySelector('.journal-popover');
        closePopovers(cell);
        cell.classList.add('is-open');
        cell.querySelector('.journal-cell-trigger').setAttribute('aria-expanded', 'true');
        activePopover = popover;
        popover.hidden = false;
        positionPopover(cell);
        const warning = popoverElement(cell, '.journal-warning');
        warning.hidden = cell.dataset.attendanceStatus !== 'absent';
        const message = popoverElement(cell, '.journal-cell-message');
        message.hidden = true;
    }

    function columnGradeType(cell) {
        const td = cell.closest('td');
        const header = journal.querySelector('.journal-table thead tr:nth-child(2)').cells[td.cellIndex];
        const typeSelect = header ? header.querySelector('.column-grade-type') : null;
        return typeSelect ? typeSelect.value : '';
    }

    async function saveColumnGradeType(select) {
        const header = select.closest('.date-header');
        const previousValue = select.dataset.savedValue;
        const payload = new FormData();
        payload.append('csrf_token', csrfToken);
        payload.append('action', 'set_lesson_type');
        payload.append('class_id', journal.dataset.classId);
        payload.append('subject_id', journal.dataset.subjectId);
        payload.append('period_id', journal.dataset.periodId);
        payload.append('lesson_date', header.dataset.lessonDate);
        payload.append('grade_type_id', select.value);

        select.disabled = true;

        try {
            const response = await fetch(window.location.href, {
                method: 'POST',
                headers: {
                    'Accept': 'application/json',
                    'X-Requested-With': 'XMLHttpRequest'
                },
                body: payload,
                credentials: 'same-origin'
            });
            let result;
            try {
                result = await response.json();
            } catch (error) {
                throw new Error('Сервер вернул некорректный ответ. Обновите страницу и повторите действие.');
            }

            if (!response.ok || !result.ok) {
                throw new Error(result.message || 'Не удалось сохранить тип работы.');
            }
            select.dataset.savedValue = select.value;
            showJournalToast('Тип работы сохранён!', 'success');
        } catch (error) {
            select.value = previousValue;
            showJournalToast(error.message || 'Ошибка соединения. Тип работы не сохранён.', 'error');
        } finally {
            select.disabled = false;
        }
    }

    journal.querySelectorAll('.column-grade-type').forEach(select => {
        select.dataset.savedValue = select.value;
        select.addEventListener('change', function () {
            saveColumnGradeType(this);
        });
    });

    const bulkGradeTool = journal.querySelector('.bulk-grade-tool');
    if (bulkGradeTool) {
        const dateSelect = bulkGradeTool.querySelector('.bulk-grade-date');
        const commonValueSelect = bulkGradeTool.querySelector('.bulk-grade-common-value');
        const selectUngradedButton = bulkGradeTool.querySelector('.bulk-grade-select-ungraded');
        const applyCommonButton = bulkGradeTool.querySelector('.bulk-grade-apply-common');
        const clearSelectionButton = bulkGradeTool.querySelector('.bulk-grade-clear-selection');
        const saveButton = bulkGradeTool.querySelector('.bulk-grade-save');
        const statusElement = bulkGradeTool.querySelector('.bulk-grade-status');
        const studentRows = Array.from(bulkGradeTool.querySelectorAll('.bulk-grade-student'));
        const cellsByKey = new Map();
        let isSavingBulkGrades = false;
        let currentDate = dateSelect.value;

        journal.querySelectorAll('.journal-cell').forEach(cell => {
            cellsByKey.set(`${cell.dataset.studentId}:${cell.dataset.lessonDate}`, cell);
        });

        function setBulkStatus(message, isError) {
            statusElement.textContent = message;
            statusElement.classList.toggle('is-error', Boolean(isError));
        }

        function updateBulkSaveState() {
            const selectedRows = studentRows.filter(row => row.querySelector('.bulk-grade-student-checkbox').checked);
            const hasMissingValues = selectedRows.some(row => !row.querySelector('.bulk-grade-student-value').value);
            saveButton.disabled = isSavingBulkGrades || selectedRows.length === 0 || hasMissingValues;
        }

        function refreshBulkRows() {
            studentRows.forEach(row => {
                const studentId = row.dataset.studentId;
                const cell = cellsByKey.get(`${studentId}:${dateSelect.value}`);
                const checkbox = row.querySelector('.bulk-grade-student-checkbox');
                const valueSelect = row.querySelector('.bulk-grade-student-value');
                const rowStatus = row.querySelector('.bulk-grade-student-status');
                const existingValue = cell ? cell.dataset.gradeValue : '';

                row.classList.remove('has-error');
                row.querySelector('.bulk-grade-student-status').classList.remove('is-error');
                if (!cell) {
                    checkbox.checked = false;
                    checkbox.disabled = true;
                    valueSelect.value = '';
                    valueSelect.disabled = true;
                    row.classList.add('is-existing');
                    rowStatus.textContent = 'Для выбранной даты ячейка недоступна.';
                } else if (existingValue) {
                    checkbox.checked = false;
                    checkbox.disabled = true;
                    valueSelect.value = '';
                    valueSelect.disabled = true;
                    row.classList.add('is-existing');
                    rowStatus.textContent = `Уже выставлена оценка ${existingValue} — массово не изменяется.`;
                } else {
                    checkbox.disabled = isSavingBulkGrades;
                    valueSelect.disabled = isSavingBulkGrades || !checkbox.checked;
                    row.classList.remove('is-existing');
                    rowStatus.textContent = '';
                }
            });
            updateBulkSaveState();
        }

        function getBulkEntries() {
            return studentRows
                .filter(row => row.querySelector('.bulk-grade-student-checkbox').checked)
                .map(row => ({
                    row,
                    student_id: row.dataset.studentId,
                    grade_value: row.querySelector('.bulk-grade-student-value').value
                }));
        }

        dateSelect.addEventListener('change', function () {
            const hasPendingSelection = studentRows.some(row =>
                row.querySelector('.bulk-grade-student-checkbox').checked
                || row.querySelector('.bulk-grade-student-value').value
            );
            if (hasPendingSelection && !window.confirm('Есть несохранённые оценки. Сменить дату и очистить их?')) {
                dateSelect.value = currentDate;
                return;
            }

            studentRows.forEach(row => {
                row.querySelector('.bulk-grade-student-checkbox').checked = false;
                row.querySelector('.bulk-grade-student-value').value = '';
            });
            currentDate = dateSelect.value;
            setBulkStatus('Выберите учеников и оценку. Уже выставленные оценки будут пропущены.', false);
            refreshBulkRows();
        });

        studentRows.forEach(row => {
            const checkbox = row.querySelector('.bulk-grade-student-checkbox');
            const valueSelect = row.querySelector('.bulk-grade-student-value');

            checkbox.addEventListener('change', function () {
                valueSelect.disabled = isSavingBulkGrades || !checkbox.checked;
                if (!checkbox.checked) {
                    valueSelect.value = '';
                }
                row.classList.remove('has-error');
                updateBulkSaveState();
            });

            valueSelect.addEventListener('change', function () {
                row.classList.remove('has-error');
                row.querySelector('.bulk-grade-student-status').classList.remove('is-error');
                row.querySelector('.bulk-grade-student-status').textContent = '';
                updateBulkSaveState();
            });
        });

        selectUngradedButton.addEventListener('click', function () {
            let selectedCount = 0;
            studentRows.forEach(row => {
                const checkbox = row.querySelector('.bulk-grade-student-checkbox');
                if (!checkbox.disabled) {
                    checkbox.checked = true;
                    row.querySelector('.bulk-grade-student-value').disabled = false;
                    selectedCount++;
                }
            });
            setBulkStatus(selectedCount
                ? `Выбрано учеников без оценки: ${selectedCount}. Примените общую оценку или укажите разные оценки.`
                : 'На эту дату нет учеников без оценки.', false);
            updateBulkSaveState();
        });

        applyCommonButton.addEventListener('click', function () {
            const selectedRows = studentRows.filter(row => row.querySelector('.bulk-grade-student-checkbox').checked);
            if (!selectedRows.length) {
                setBulkStatus('Сначала выберите учеников.', true);
                return;
            }
            if (!commonValueSelect.value) {
                setBulkStatus('Сначала выберите общую оценку.', true);
                return;
            }

            selectedRows.forEach(row => {
                row.querySelector('.bulk-grade-student-value').value = commonValueSelect.value;
                row.classList.remove('has-error');
            });
            setBulkStatus(`Оценка ${commonValueSelect.value} применена к ${selectedRows.length} ученикам. При необходимости измените отдельные оценки.`, false);
            updateBulkSaveState();
        });

        clearSelectionButton.addEventListener('click', function () {
            studentRows.forEach(row => {
                row.querySelector('.bulk-grade-student-checkbox').checked = false;
                row.querySelector('.bulk-grade-student-value').value = '';
            });
            refreshBulkRows();
            setBulkStatus('Выбор и несохранённые оценки очищены.', false);
        });

        saveButton.addEventListener('click', async function () {
            const entries = getBulkEntries();
            if (!entries.length) {
                setBulkStatus('Выберите хотя бы одного ученика.', true);
                return;
            }
            const missingEntries = entries.filter(entry => !entry.grade_value);
            if (missingEntries.length) {
                missingEntries.forEach(entry => {
                    entry.row.classList.add('has-error');
                    const rowStatus = entry.row.querySelector('.bulk-grade-student-status');
                    rowStatus.textContent = 'Выберите оценку.';
                    rowStatus.classList.add('is-error');
                });
                setBulkStatus('Укажите оценку для каждого выбранного ученика.', true);
                updateBulkSaveState();
                return;
            }

            const lessonHeader = Array.from(journal.querySelectorAll('.date-header'))
                .find(header => header.dataset.lessonDate === dateSelect.value);
            const gradeTypeSelect = lessonHeader ? lessonHeader.querySelector('.column-grade-type') : null;
            if (!gradeTypeSelect) {
                setBulkStatus('Не удалось определить тип работы для выбранной даты.', true);
                return;
            }

            const payload = new FormData();
            payload.append('csrf_token', csrfToken);
            payload.append('action', 'bulk_set_grade');
            payload.append('class_id', journal.dataset.classId);
            payload.append('subject_id', journal.dataset.subjectId);
            payload.append('period_id', journal.dataset.periodId);
            payload.append('lesson_date', dateSelect.value);
            payload.append('grade_type_id', gradeTypeSelect.value);
            payload.append('grades', JSON.stringify(entries.map(entry => ({
                student_id: entry.student_id,
                grade_value: entry.grade_value
            }))));

            isSavingBulkGrades = true;
            saveButton.disabled = true;
            selectUngradedButton.disabled = true;
            applyCommonButton.disabled = true;
            clearSelectionButton.disabled = true;
            dateSelect.disabled = true;
            commonValueSelect.disabled = true;
            refreshBulkRows();
            setBulkStatus('Сохраняем оценки…', false);

            try {
                const response = await fetch(window.location.href, {
                    method: 'POST',
                    headers: {
                        'Accept': 'application/json',
                        'X-Requested-With': 'XMLHttpRequest'
                    },
                    body: payload,
                    credentials: 'same-origin'
                });
                let result;
                try {
                    result = await response.json();
                } catch (error) {
                    throw new Error('Сервер вернул некорректный ответ. Обновите страницу и повторите действие.');
                }
                if (!response.ok || !result.ok) {
                    throw new Error(result.message || 'Не удалось сохранить пакет оценок.');
                }

                (result.saved || []).forEach(saved => {
                    const cell = cellsByKey.get(`${saved.student_id}:${dateSelect.value}`);
                    if (cell) {
                        updateCellDisplay(cell, saved.grade_value, cell.dataset.attendanceStatus || 'present');
                        cell.dataset.gradeTypeId = String(saved.grade_type_id || '');
                        cell.dataset.gradeWeightId = saved.grade_weight_id ? String(saved.grade_weight_id) : '';
                        updateAverage(cell, saved.average);
                    }
                    const row = studentRows.find(item => item.dataset.studentId === String(saved.student_id));
                    if (row) {
                        row.querySelector('.bulk-grade-student-checkbox').checked = false;
                        row.querySelector('.bulk-grade-student-value').value = '';
                    }
                });

                (result.skipped || []).forEach(skipped => {
                    const cell = cellsByKey.get(`${skipped.student_id}:${dateSelect.value}`);
                    if (cell) {
                        updateCellDisplay(cell, skipped.grade_value, cell.dataset.attendanceStatus || 'present');
                    }
                    const row = studentRows.find(item => item.dataset.studentId === String(skipped.student_id));
                    if (row) {
                        row.querySelector('.bulk-grade-student-checkbox').checked = false;
                        row.querySelector('.bulk-grade-student-value').value = '';
                    }
                });

                refreshBulkRows();
                const savedCount = (result.saved || []).length;
                const skippedCount = (result.skipped || []).length;
                const summary = `Сохранено: ${savedCount}. Уже выставленные оценки пропущены: ${skippedCount}.`;
                setBulkStatus(summary, false);
                showJournalToast(summary, 'success');
            } catch (error) {
                setBulkStatus(error.message || 'Ошибка соединения. Оценки не сохранены.', true);
                showJournalToast(error.message || 'Ошибка соединения. Оценки не сохранены.', 'error');
            } finally {
                isSavingBulkGrades = false;
                selectUngradedButton.disabled = false;
                applyCommonButton.disabled = false;
                clearSelectionButton.disabled = false;
                dateSelect.disabled = false;
                commonValueSelect.disabled = false;
                refreshBulkRows();
            }
        });

        refreshBulkRows();
    }

    document.addEventListener('click', async function (event) {
        const trigger = event.target.closest('.journal-cell-trigger');
        if (trigger) {
            openPopover(trigger.closest('.journal-cell'));
            return;
        }

        const cell = event.target.closest('.journal-cell') || (event.target.closest('.journal-popover') ? activeCell : null);
        if (!cell) {
            return;
        }

        const gradeDeleteButton = event.target.closest('.journal-grade-delete');
        if (gradeDeleteButton) {
            await sendAction(cell, 'clear_grade', { grade_id: gradeDeleteButton.dataset.gradeId });
            return;
        }

        const gradeButton = event.target.closest('.grade-action');
        if (gradeButton) {
            const gradeValue = gradeButton.dataset.gradeValue;
            const isAbsent = cell.dataset.attendanceStatus === 'absent';
            popoverElement(cell, '.journal-warning').hidden = !isAbsent;
            await sendAction(cell, 'set_grade', {
                grade_value: gradeValue,
                grade_type_id: columnGradeType(cell)
            });
            return;
        }

        const attendanceButton = event.target.closest('.attendance-action');
        if (attendanceButton) {
            const requestedStatus = attendanceButton.dataset.attendanceStatus;
            const nextStatus = requestedStatus !== 'present' && requestedStatus === cell.dataset.attendanceStatus
                ? 'present'
                : requestedStatus;
            await sendAction(cell, 'set_attendance', { attendance_status: nextStatus });
            return;
        }

        if (event.target.closest('.clear-action')) {
            await sendAction(cell, 'clear_grade', {});
            return;
        }

        if (event.target.closest('.save-meta-action')) {
            const metaType = popoverElement(cell, '.grade-meta-type');
            const metaWeight = popoverElement(cell, '.grade-meta-weight');
            if (!metaType || !metaWeight || !cell.dataset.gradeValue) {
                return;
            }
            let gradeId = '';
            try {
                const gradeList = JSON.parse(cell.dataset.gradeList || '[]');
                gradeId = gradeList.length ? String(gradeList[0].id) : '';
            } catch (error) {
                gradeId = '';
            }
            await sendAction(cell, 'set_grade', {
                grade_value: cell.dataset.gradeValue,
                grade_type_id: metaType.value,
                grade_weight_id: metaWeight.value,
                grade_id: gradeId
            });
        }
    });

    document.addEventListener('click', function (event) {
        if (activeCell && !activeCell.contains(event.target) && !event.target.closest('.journal-popover')) {
            closePopovers(null);
        }
    });

    window.addEventListener('scroll', function () {
        if (activeCell) {
            positionPopover(activeCell);
        }
    }, true);

    window.addEventListener('resize', function () {
        if (activeCell) {
            positionPopover(activeCell);
        }
    });

    document.addEventListener('keydown', function (event) {
        if (event.key === 'Escape') {
            closePopovers(null);
            return;
        }

        const trigger = event.target.closest && event.target.closest('.journal-cell-trigger');
        if (!trigger) {
            return;
        }
        if (['ArrowLeft', 'ArrowRight', 'ArrowUp', 'ArrowDown'].includes(event.key)) {
            event.preventDefault();
            const current = trigger.closest('.journal-cell');
            const currentRow = current.closest('tr');
            const cellIndex = current.closest('td').cellIndex;
            let targetRow = currentRow;
            let targetCellIndex = cellIndex;
            if (event.key === 'ArrowLeft') {
                targetCellIndex--;
            } else if (event.key === 'ArrowRight') {
                targetCellIndex++;
            } else {
                targetRow = event.key === 'ArrowUp' ? currentRow.previousElementSibling : currentRow.nextElementSibling;
            }
            const target = targetRow && targetRow.cells[targetCellIndex];
            const targetCell = target && target.querySelector('.journal-cell');
            if (targetCell) {
                targetCell.querySelector('.journal-cell-trigger').focus();
            }
            return;
        }

        const cell = trigger.closest('.journal-cell');
        if (['5', '4', '3', '2'].includes(event.key) || ['н', 'Н', 'n', 'N'].includes(event.key)) {
            event.preventDefault();
            openPopover(cell, false);
            if (['н', 'Н', 'n', 'N'].includes(event.key)) {
                const nextStatus = cell.dataset.attendanceStatus === 'absent' ? 'present' : 'absent';
                sendAction(cell, 'set_attendance', { attendance_status: nextStatus });
            } else {
                const isAbsent = cell.dataset.attendanceStatus === 'absent';
                popoverElement(cell, '.journal-warning').hidden = !isAbsent;
                sendAction(cell, 'set_grade', {
                    grade_value: event.key,
                    grade_type_id: columnGradeType(cell)
                });
            }
        } else if (event.key === 'Delete' || event.key === 'Backspace') {
            event.preventDefault();
            openPopover(cell);
            sendAction(cell, 'clear_grade', {});
        }
    });
});
