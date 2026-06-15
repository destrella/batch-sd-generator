const appState = {
    snippets: [],
    prompts: [],
    selectedIds: new Set(),
    promptSearch: '',
    webui: null,
    preset: null,
    settings: null,
    generators: [],
    dimensions: [],
    busy: false,
    generationPollTimer: null,
    loggedStarts: new Set(),
    loggedRows: new Set(),
    loggedDone: false,
    startupErrorShown: false,
    webuiStarting: false,
};

const kindLabels = {
    initial: 'Texto inicial',
    final: 'Texto final',
    negative: 'Prompt negativo',
};

const fields = ['scene', 'outfit', 'pose', 'framing', 'expression'];

document.addEventListener('DOMContentLoaded', () => {
    bindNavigation();
    bindForms();
    bindTableActions();
    bindWebuiActions();
    loadState();
});

function qs(selector, root = document) {
    return root.querySelector(selector);
}

function qsa(selector, root = document) {
    return Array.from(root.querySelectorAll(selector));
}

function escapeHtml(value) {
    return String(value ?? '')
        .replaceAll('&', '&amp;')
        .replaceAll('<', '&lt;')
        .replaceAll('>', '&gt;')
        .replaceAll('"', '&quot;')
        .replaceAll("'", '&#039;');
}

function normalizePromptPart(value) {
    return String(value ?? '').trim().replace(/\s+/g, ' ').replace(/^[,.\s]+|[,.\s]+$/g, '');
}

function buildPromptPreview(parts) {
    return parts.map(normalizePromptPart).filter(Boolean).join(', ');
}

async function api(action, options = {}) {
    const response = await fetch(`api.php?action=${encodeURIComponent(action)}`, options);
    const payload = await response.json().catch(() => null);

    if (!response.ok || !payload?.ok) {
        throw new Error(payload?.error || response.statusText || 'Error de API');
    }

    return payload;
}

function jsonOptions(payload) {
    return {
        method: 'POST',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify(payload),
    };
}

async function loadState() {
    try {
        const data = await api('state');
        appState.snippets = data.snippets || [];
        appState.prompts = data.prompts || [];
        appState.webui = data.webui || null;
        appState.preset = data.preset || null;
        appState.settings = data.settings || null;
        appState.generators = data.generators || [];
        appState.dimensions = data.dimension_options || [];
        pruneSelection();
        renderAll();
        resumeGenerationState(data.generation_state || null);
    } catch (error) {
        showToast(error.message);
    }
}

function bindNavigation() {
    qsa('[data-view-button]').forEach((button) => {
        button.addEventListener('click', () => {
            const view = button.dataset.viewButton;
            qsa('[data-view-button]').forEach((item) => item.classList.toggle('is-active', item === button));
            qsa('.view').forEach((section) => section.classList.toggle('is-active', section.id === `view-${view}`));
        });
    });
}

function bindForms() {
    qs('#prompt-form').addEventListener('submit', savePrompt);
    qs('#clear-form').addEventListener('click', clearPromptForm);
    qs('#snippet-form').addEventListener('submit', saveSnippet);
    qs('#reset-snippet').addEventListener('click', resetSnippetForm);
    qs('#generator-select').addEventListener('change', updateGeneratorSetting);
    qs('#edit-form').addEventListener('submit', savePromptEdit);
    qs('#cancel-edit').addEventListener('click', closePromptEditor);
    qs('#close-edit').addEventListener('click', closePromptEditor);

    ['#initial-select', '#final-select', '#negative-select', '#aspect-ratio', ...fields.map((field) => `#${field}`)]
        .forEach((selector) => qs(selector).addEventListener('input', updatePromptPreview));

    ['#edit-initial-select', '#edit-final-select', '#edit-negative-select'].forEach((selector) => {
        qs(selector).addEventListener('input', updateEditGeneratedTexts);
    });

    fields.forEach((field) => {
        qs(`#edit-${field}`).addEventListener('input', updateEditGeneratedTexts);
    });
}

function bindTableActions() {
    qs('#prompt-table-body').addEventListener('change', (event) => {
        if (!event.target.matches('[data-row-check]')) {
            return;
        }

        const id = Number(event.target.value);

        if (event.target.checked) {
            appState.selectedIds.add(id);
        } else {
            appState.selectedIds.delete(id);
        }

        renderPromptTable();
        updateGenerateButtonText();
    });

    qs('#prompt-table-body').addEventListener('click', (event) => {
        const button = event.target.closest('[data-edit-prompt]');

        if (!button) {
            return;
        }

        openPromptEditor(Number(button.dataset.editPrompt));
    });

    qs('#select-pending').addEventListener('click', () => {
        filteredPromptRows()
            .filter((row) => Number(row.status) === 0)
            .forEach((row) => appState.selectedIds.add(Number(row.index)));
        renderPromptTable();
        updateGenerateButtonText();
    });

    qs('#clear-selection').addEventListener('click', () => {
        appState.selectedIds.clear();
        renderPromptTable();
        updateGenerateButtonText();
    });

    qs('#delete-selected').addEventListener('click', deleteSelectedPrompts);
    qs('#mark-pending').addEventListener('click', () => setSelectedStatus(false));
    qs('#mark-generated').addEventListener('click', () => setSelectedStatus(true));
    qs('#import-prompts-jsonl').addEventListener('click', () => qs('#import-prompts-jsonl-file').click());
    qs('#import-prompts-jsonl-file').addEventListener('change', importPromptsJsonl);
    qs('#prompt-search').addEventListener('input', updatePromptSearch);
    qs('#include-all').addEventListener('change', updateGenerateButtonText);
    qs('#generate-selected').addEventListener('click', startGeneration);
}

function bindWebuiActions() {
    qs('#start-webui').addEventListener('click', startWebui);
    qs('#stop-webui').addEventListener('click', stopWebui);
    qs('#refresh-webui').addEventListener('click', refreshWebuiStatus);
    qs('#webui-model').addEventListener('change', updateModelSetting);
    qs('#generation-steps').addEventListener('input', updateStepsDisplay);
    qs('#generation-steps').addEventListener('change', updateStepsSetting);
}

function renderAll() {
    renderGeneratorSettings();
    renderDimensionSelects();
    renderSnippetSelects();
    renderEditSnippetSelects();
    renderSnippetLists();
    renderPromptTable();
    renderWebuiStatus();
    updatePromptPreview();
    updateGenerateButtonText();
    updatePromptSearchCount();
    qs('#prompt-count').textContent = `${appState.prompts.length} fila${appState.prompts.length === 1 ? '' : 's'}`;
}

function selectedGeneratorKey() {
    return appState.settings?.selected_generator || appState.webui?.generator || 'a1111';
}

function selectedGeneratorLabel(short = false) {
    const key = selectedGeneratorKey();
    const generator = appState.generators.find((item) => item.value === key);

    if (!generator) {
        return key === 'comfyui' ? 'ComfyUI' : (short ? 'A1111' : 'Automatic1111');
    }

    return short ? (generator.short_label || generator.label) : generator.label;
}

function renderGeneratorSettings() {
    const select = qs('#generator-select');

    if (!select) {
        return;
    }

    const current = selectedGeneratorKey();
    const options = (appState.generators.length ? appState.generators : [
        { value: 'a1111', label: 'Automatic1111', short_label: 'A1111' },
        { value: 'comfyui', label: 'ComfyUI', short_label: 'ComfyUI' },
    ]);

    select.innerHTML = options
        .map((generator) => `<option value="${escapeHtml(generator.value)}">${escapeHtml(generator.short_label || generator.label)}</option>`)
        .join('');
    select.value = current;
}

function renderDimensionSelects() {
    const dimensions = appState.dimensions.length ? appState.dimensions : [
        { value: 'vertical', label: 'Vertical', width: 600, height: 800 },
        { value: 'horizontal', label: 'Horizontal', width: 800, height: 600 },
    ];

    ['#aspect-ratio', '#edit-aspect-ratio'].forEach((selector) => {
        const select = qs(selector);
        const current = select.value;

        select.innerHTML = dimensions
            .map((dimension) => `<option value="${escapeHtml(dimension.value)}">${escapeHtml(dimension.label)}</option>`)
            .join('');

        if (current && dimensions.some((dimension) => dimension.value === current)) {
            select.value = current;
        } else {
            select.value = dimensions[0]?.value || 'vertical';
        }
    });
}

function groupedSnippets(kind) {
    return appState.snippets.filter((snippet) => snippet.kind === kind);
}

function defaultSnippetId(kind) {
    const snippets = groupedSnippets(kind);
    const filled = snippets.find((snippet) => normalizePromptPart(snippet.body) !== '');

    return String((filled || snippets[0] || {}).id || '');
}

function renderSnippetSelects() {
    const targets = [
        ['initial', qs('#initial-select')],
        ['final', qs('#final-select')],
        ['negative', qs('#negative-select')],
    ];

    targets.forEach(([kind, select]) => {
        const current = select.value;
        const options = groupedSnippets(kind)
            .map((snippet) => `<option value="${snippet.id}">${escapeHtml(snippet.name)}</option>`)
            .join('');
        select.innerHTML = options;

        if (current && qsa(`option[value="${CSS.escape(current)}"]`, select).length) {
            select.value = current;
        } else {
            select.value = defaultSnippetId(kind);
        }
    });
}

function renderEditSnippetSelects() {
    const targets = [
        ['initial', qs('#edit-initial-select')],
        ['final', qs('#edit-final-select')],
        ['negative', qs('#edit-negative-select')],
    ];

    targets.forEach(([kind, select]) => {
        const current = select.value;
        const options = groupedSnippets(kind)
            .map((snippet) => `<option value="${snippet.id}">${escapeHtml(snippet.name)}</option>`)
            .join('');
        select.innerHTML = options;

        if (current && qsa(`option[value="${CSS.escape(current)}"]`, select).length) {
            select.value = current;
        } else {
            select.value = defaultSnippetId(kind);
        }
    });
}

function renderSnippetLists() {
    ['initial', 'final', 'negative'].forEach((kind) => {
        const container = qs(`#${kind}-snippets`);
        const rows = groupedSnippets(kind);

        container.innerHTML = rows.map((snippet) => `
            <article class="snippet-item">
                <strong>${escapeHtml(snippet.name)}</strong>
                <p>${escapeHtml(snippet.body || 'Vacío')}</p>
                <div class="actions">
                    <button class="ghost-button" type="button" data-edit-snippet="${snippet.id}">Editar</button>
                    <button class="danger-button" type="button" data-delete-snippet="${snippet.id}">Eliminar</button>
                </div>
            </article>
        `).join('');

        container.querySelectorAll('[data-edit-snippet]').forEach((button) => {
            button.addEventListener('click', () => editSnippet(Number(button.dataset.editSnippet)));
        });

        container.querySelectorAll('[data-delete-snippet]').forEach((button) => {
            button.addEventListener('click', () => deleteSnippet(Number(button.dataset.deleteSnippet)));
        });
    });
}

function getSnippetText(selectId) {
    const selectedId = Number(qs(selectId).value);
    const snippet = appState.snippets.find((item) => Number(item.id) === selectedId);

    return snippet?.body || '';
}

function snippetBodyById(id) {
    const snippet = appState.snippets.find((item) => Number(item.id) === Number(id));

    return snippet?.body || '';
}

function updatePromptPreview() {
    const prompt = buildPromptPreview([
        getSnippetText('#initial-select'),
        ...fields.map((field) => qs(`#${field}`).value),
        getSnippetText('#final-select'),
    ]);

    qs('#prompt-preview').textContent = prompt || ' ';
    qs('#negative-preview').textContent = normalizePromptPart(getSnippetText('#negative-select')) || ' ';
}

async function savePrompt(event) {
    event.preventDefault();

    const payload = {
        initial_id: Number(qs('#initial-select').value),
        final_id: Number(qs('#final-select').value),
        negative_id: Number(qs('#negative-select').value),
        aspect_ratio: qs('#aspect-ratio').value,
    };

    fields.forEach((field) => {
        payload[field] = qs(`#${field}`).value;
    });

    try {
        const data = await api('save-prompt', jsonOptions(payload));
        appState.prompts = data.prompts || [];
        renderPromptTable();
        updateGenerateButtonText();
        qs('#prompt-count').textContent = `${appState.prompts.length} fila${appState.prompts.length === 1 ? '' : 's'}`;
        showToast(`Prompt #${data.index} guardado`);
        clearPromptTextareas();
    } catch (error) {
        showToast(error.message);
    }
}

function clearPromptTextareas() {
    fields.forEach((field) => {
        qs(`#${field}`).value = '';
    });
    updatePromptPreview();
}

function clearPromptForm() {
    clearPromptTextareas();
}

async function saveSnippet(event) {
    event.preventDefault();

    const payload = {
        id: qs('#snippet-id').value ? Number(qs('#snippet-id').value) : null,
        kind: qs('#snippet-kind').value,
        name: qs('#snippet-name').value,
        body: qs('#snippet-body').value,
    };

    try {
        const data = await api('save-snippet', jsonOptions(payload));
        appState.snippets = data.snippets || [];
        resetSnippetForm();
        renderSnippetSelects();
        renderEditSnippetSelects();
        renderSnippetLists();
        updatePromptPreview();
        updateEditGeneratedTexts();
        showToast('Texto guardado');
    } catch (error) {
        showToast(error.message);
    }
}

async function saveSettings(payload, successMessage) {
    try {
        const data = await api('save-settings', jsonOptions(payload));
        appState.settings = data.settings || appState.settings;
        appState.generators = data.generators || appState.generators;
        appState.dimensions = data.dimension_options || appState.dimensions;
        appState.webui = data.webui || appState.webui;
        appState.preset = data.preset || appState.preset;
        renderAll();
        showToast(successMessage);
    } catch (error) {
        showToast(error.message);
        renderAll();
    }
}

function updateGeneratorSetting(event) {
    saveSettings(
        { selected_generator: event.currentTarget.value },
        `Generador: ${event.currentTarget.selectedOptions[0]?.textContent || event.currentTarget.value}`,
    );
}

function updateModelSetting(event) {
    saveSettings(
        { selected_model: event.currentTarget.value },
        `Modelo: ${event.currentTarget.selectedOptions[0]?.textContent || event.currentTarget.value}`,
    );
}

function updateStepsDisplay(event) {
    renderStepsValue(Number(event.currentTarget.value));
}

function updateStepsSetting(event) {
    const value = clampedSteps(Number(event.currentTarget.value));
    event.currentTarget.value = String(value);
    renderStepsValue(value);
    saveSettings({ steps: value }, `Pasos: ${value}`);
}

function clampedSteps(value) {
    const min = Number(appState.preset?.steps_min || 6);
    const max = Number(appState.preset?.steps_max || 50);

    return Math.max(min, Math.min(max, Math.round(Number(value) || appState.preset?.steps || 40)));
}

function renderStepsValue(value) {
    const steps = clampedSteps(value);
    qs('#generation-steps-value').textContent = `${steps} pasos`;
}

function editSnippet(id) {
    const snippet = appState.snippets.find((item) => Number(item.id) === id);

    if (!snippet) {
        return;
    }

    qs('#snippet-id').value = snippet.id;
    qs('#snippet-kind').value = snippet.kind;
    qs('#snippet-name').value = snippet.name;
    qs('#snippet-body').value = snippet.body;
    qsa('[data-view-button]').find((button) => button.dataset.viewButton === 'settings')?.click();
    qs('#snippet-name').focus();
}

async function deleteSnippet(id) {
    if (!window.confirm('Eliminar texto reusable?')) {
        return;
    }

    try {
        const data = await api('delete-snippet', jsonOptions({ id }));
        appState.snippets = data.snippets || [];
        renderSnippetSelects();
        renderEditSnippetSelects();
        renderSnippetLists();
        updatePromptPreview();
        updateEditGeneratedTexts();
        showToast('Texto eliminado');
    } catch (error) {
        showToast(error.message);
    }
}

function resetSnippetForm() {
    qs('#snippet-id').value = '';
    qs('#snippet-kind').value = 'initial';
    qs('#snippet-name').value = '';
    qs('#snippet-body').value = '';
}

function renderPromptTable() {
    const body = qs('#prompt-table-body');
    const rows = filteredPromptRows();

    updatePromptSearchCount(rows.length);

    if (rows.length === 0) {
        body.innerHTML = `
            <tr>
                <td colspan="14">
                    <div class="empty-table">Sin resultados para la búsqueda actual.</div>
                </td>
            </tr>
        `;
        return;
    }

    body.innerHTML = rows.map((row) => {
        const id = Number(row.index);
        const selected = appState.selectedIds.has(id);
        const done = Number(row.status) === 1;

        return `
            <tr class="${selected ? 'is-selected' : ''}">
                <td><input type="checkbox" data-row-check value="${id}" ${selected ? 'checked' : ''} aria-label="Seleccionar ${id}"></td>
                <td><strong>${id}</strong></td>
                <td><span class="mini-pill ${done ? 'is-done' : ''}">${done ? 'Generada' : 'Pendiente'}</span></td>
                <td>${orientationLabelForRow(row)}</td>
                <td><div class="cell-text ref-cell">${escapeHtml(row.initial_text_name)}</div></td>
                <td><div class="cell-text ref-cell">${escapeHtml(row.final_text_name)}</div></td>
                <td><div class="cell-text ref-cell">${escapeHtml(row.negative_text_name)}</div></td>
                <td><div class="cell-text">${escapeHtml(row.scene)}</div></td>
                <td><div class="cell-text">${escapeHtml(row.outfit)}</div></td>
                <td><div class="cell-text">${escapeHtml(row.pose)}</div></td>
                <td><div class="cell-text">${escapeHtml(row.framing)}</div></td>
                <td><div class="cell-text">${escapeHtml(row.expression)}</div></td>
                <td><div class="cell-text">${escapeHtml(row.prompt)}</div></td>
                <td><button class="ghost-button compact-button" type="button" data-edit-prompt="${id}">Editar</button></td>
            </tr>
        `;
    }).join('');
}

function filteredPromptRows() {
    const query = appState.promptSearch.trim().toLowerCase();

    if (query === '') {
        return appState.prompts;
    }

    return appState.prompts.filter((row) => String(row.prompt || '').toLowerCase().includes(query));
}

function updatePromptSearch(event) {
    appState.promptSearch = event.currentTarget.value;
    renderPromptTable();
}

function updatePromptSearchCount(visibleCount = filteredPromptRows().length) {
    const counter = qs('#prompt-search-count');

    if (!counter) {
        return;
    }

    const total = appState.prompts.length;
    counter.textContent = appState.promptSearch.trim()
        ? `${visibleCount} / ${total} filas`
        : `${total} fila${total === 1 ? '' : 's'}`;
}

function dimensionValueForRow(row) {
    const width = Number(row.width);
    const height = Number(row.height);

    return width > height ? 'horizontal' : 'vertical';
}

function orientationLabelForRow(row) {
    return dimensionValueForRow(row) === 'horizontal' ? 'Horizontal' : 'Vertical';
}

function openPromptEditor(id) {
    const row = appState.prompts.find((item) => Number(item.index) === id);

    if (!row) {
        showToast('No se encontró la fila');
        return;
    }

    qs('#edit-index').value = row.index;
    qs('#edit-title').textContent = `Editar fila #${row.index}`;
    fields.forEach((field) => {
        qs(`#edit-${field}`).value = row[field] || '';
    });
    qs('#edit-initial-select').value = row.initial_text_id || '';
    qs('#edit-final-select').value = row.final_text_id || '';
    qs('#edit-negative-select').value = row.negative_text_id || '';
    qs('#edit-aspect-ratio').value = dimensionValueForRow(row);
    qs('#edit-status').checked = Number(row.status) === 1;
    updateEditGeneratedTexts();

    const dialog = qs('#edit-dialog');

    if (typeof dialog.showModal === 'function') {
        dialog.showModal();
    } else {
        dialog.setAttribute('open', 'open');
    }
}

function closePromptEditor() {
    const dialog = qs('#edit-dialog');

    if (typeof dialog.close === 'function') {
        dialog.close();
    } else {
        dialog.removeAttribute('open');
    }
}

function buildEditPrompt() {
    return buildPromptPreview([
        snippetBodyById(qs('#edit-initial-select').value),
        ...fields.map((field) => qs(`#edit-${field}`).value),
        snippetBodyById(qs('#edit-final-select').value),
    ]);
}

function updateEditGeneratedTexts() {
    if (!qs('#edit-dialog').open && qs('#edit-index').value === '') {
        return;
    }

    qs('#edit-prompt').value = buildEditPrompt();
    qs('#edit-negative-prompt').value = normalizePromptPart(snippetBodyById(qs('#edit-negative-select').value));
}

async function savePromptEdit(event) {
    event.preventDefault();

    const payload = {
        index: Number(qs('#edit-index').value),
        initial_text_id: Number(qs('#edit-initial-select').value),
        final_text_id: Number(qs('#edit-final-select').value),
        negative_text_id: Number(qs('#edit-negative-select').value),
        aspect_ratio: qs('#edit-aspect-ratio').value,
        status: qs('#edit-status').checked,
    };

    fields.forEach((field) => {
        payload[field] = qs(`#edit-${field}`).value;
    });

    try {
        const data = await api('update-prompt', jsonOptions(payload));
        appState.prompts = data.prompts || [];
        pruneSelection();
        renderPromptTable();
        updateGenerateButtonText();
        closePromptEditor();
        showToast(`Fila #${payload.index} actualizada`);
    } catch (error) {
        showToast(error.message);
    }
}

function pruneSelection() {
    const valid = new Set(appState.prompts.map((row) => Number(row.index)));

    appState.selectedIds.forEach((id) => {
        if (!valid.has(id)) {
            appState.selectedIds.delete(id);
        }
    });
}

async function deleteSelectedPrompts() {
    const ids = Array.from(appState.selectedIds);

    if (ids.length === 0) {
        showToast('Selecciona una o más filas');
        return;
    }

    if (!window.confirm(`Eliminar ${ids.length} fila${ids.length === 1 ? '' : 's'}?`)) {
        return;
    }

    try {
        const data = await api('delete-prompts', jsonOptions({ ids }));
        appState.prompts = data.prompts || [];
        appState.selectedIds.clear();
        renderPromptTable();
        updateGenerateButtonText();
        qs('#prompt-count').textContent = `${appState.prompts.length} fila${appState.prompts.length === 1 ? '' : 's'}`;
        showToast('Filas eliminadas');
    } catch (error) {
        showToast(error.message);
    }
}

async function setSelectedStatus(status) {
    const ids = Array.from(appState.selectedIds);

    if (ids.length === 0) {
        showToast('Selecciona una o más filas');
        return;
    }

    try {
        const data = await api('set-status', jsonOptions({ ids, status }));
        appState.prompts = data.prompts || [];
        renderPromptTable();
        updateGenerateButtonText();
        showToast(status ? 'Marcadas como generadas' : 'Marcadas como pendientes');
    } catch (error) {
        showToast(error.message);
    }
}

async function importPromptsJsonl(event) {
    const input = event.currentTarget;
    const file = input.files?.[0];

    if (!file) {
        return;
    }

    const formData = new FormData();
    formData.append('jsonl', file);
    qs('#import-prompts-jsonl').disabled = true;

    try {
        const response = await fetch('api.php?action=import-jsonl', {
            method: 'POST',
            body: formData,
        });
        const data = await response.json().catch(() => null);

        if (!response.ok || !data?.ok) {
            throw new Error(data?.error || response.statusText || 'No se pudo importar el JSONL');
        }

        appState.prompts = data.prompts || [];
        pruneSelection();
        renderPromptTable();
        updateGenerateButtonText();
        qs('#prompt-count').textContent = `${appState.prompts.length} fila${appState.prompts.length === 1 ? '' : 's'}`;
        showToast(`${data.imported} fila${data.imported === 1 ? '' : 's'} importada${data.imported === 1 ? '' : 's'}`);
    } catch (error) {
        showToast(error.message);
    } finally {
        input.value = '';
        qs('#import-prompts-jsonl').disabled = false;
    }
}

function updateGenerateButtonText() {
    const button = qs('#generate-selected');
    const selected = appState.selectedIds.size;
    const includeAll = qs('#include-all').checked;
    const pending = appState.prompts.filter((row) => Number(row.status) === 0).length;

    if (selected > 0) {
        button.textContent = `Generar ${selected} seleccionada${selected === 1 ? '' : 's'}`;
    } else if (includeAll) {
        button.textContent = `Generar ${appState.prompts.length} fila${appState.prompts.length === 1 ? '' : 's'}`;
    } else {
        button.textContent = `Generar ${pending} pendiente${pending === 1 ? '' : 's'}`;
    }
}

function renderWebuiStatus() {
    const webui = appState.webui || {};
    const pill = qs('#webui-status-pill');
    const running = Boolean(webui.running);
    const generatorLabel = webui.generator_label || selectedGeneratorLabel();
    const generatorShortLabel = webui.generator_short_label || selectedGeneratorLabel(true);

    pill.textContent = running ? 'Activo' : 'Sin conexión';
    pill.title = webui.error || '';
    pill.classList.toggle('is-live', running);
    qs('#start-webui').disabled = running || appState.busy;
    qs('#stop-webui').disabled = !running;
    qs('#start-webui').textContent = `Iniciar ${generatorShortLabel}`;
    qs('#stop-webui').textContent = `Detener ${generatorShortLabel}`;
    qs('#webui-api').textContent = webui.api_base || 'http://127.0.0.1:7860';
    renderModelSelect(webui);
    qs('#webui-output').textContent = webui.output_dir || '';
    renderWebuiStatusNote(webui, running, generatorLabel);

    if (appState.preset) {
        qs('#generation-preset').textContent = appState.preset.description
            || `${generatorLabel} · ${appState.preset.sampler} · ${appState.preset.schedule_type}`;
        renderStepsControl(appState.preset);
    }
}

function renderStepsControl(preset) {
    const input = qs('#generation-steps');
    const min = Number(preset.steps_min || 6);
    const max = Number(preset.steps_max || 50);
    const steps = Math.max(min, Math.min(max, Number(preset.steps || 40)));

    input.min = String(min);
    input.max = String(max);
    input.value = String(steps);
    input.disabled = appState.busy;
    renderStepsValue(steps);
}

function renderWebuiStatusNote(webui, running, generatorLabel) {
    const note = qs('#webui-status-note');

    if (!note) {
        return;
    }

    note.classList.remove('is-visible', 'is-error');

    if (running) {
        note.textContent = `${generatorLabel} activo. La API respondió correctamente.`;
        note.classList.add('is-visible');
        return;
    }

    if (appState.webuiStarting && !running) {
        note.textContent = `Iniciando ${generatorLabel}. La API todavía no responde.`;
        note.classList.add('is-visible');
        return;
    }

    if (webui.error) {
        note.textContent = `No se pudo conectar: ${webui.error}`;
        note.classList.add('is-visible', 'is-error');
    } else {
        note.textContent = '';
    }
}

function renderModelSelect(webui) {
    const select = qs('#webui-model');
    const models = Array.isArray(webui.models) ? webui.models : [];
    const selected = webui.selected_model || webui.current_model || webui.target_model || appState.preset?.model || '';
    const options = models.length ? models : (selected ? [{ value: selected, label: selected }] : []);

    select.innerHTML = options
        .map((model) => `<option value="${escapeHtml(model.value)}">${escapeHtml(model.label || model.value)}</option>`)
        .join('');

    if (selected && options.some((model) => model.value === selected)) {
        select.value = selected;
    }

    select.disabled = appState.busy || options.length === 0;
}

async function refreshWebuiStatus(options = {}) {
    try {
        const data = await api('webui-status');
        appState.webui = data.webui || null;
        appState.preset = data.preset || appState.preset;
        appState.settings = data.settings || appState.settings;
        appState.generators = data.generators || appState.generators;
        appState.dimensions = data.dimension_options || appState.dimensions;
        renderWebuiStatus();
        if (!options.silent) {
            const label = appState.webui?.generator_short_label || selectedGeneratorLabel(true);
            showToast(appState.webui?.running ? `${label} activo` : `${label} sin conexión`);
        }
    } catch (error) {
        if (!options.silent) {
            showToast(error.message);
        }
    }
}

async function startWebui() {
    const button = qs('#start-webui');
    button.disabled = true;
    appState.startupErrorShown = false;
    appState.webuiStarting = true;

    try {
        const data = await api('start-webui', jsonOptions({}));
        appState.webui = data.webui?.status || data.webui || null;
        appState.settings = data.settings || appState.settings;
        appState.preset = data.preset || appState.preset;
        appState.webuiStarting = Boolean(data.webui?.started && !appState.webui?.running);
        renderWebuiStatus();
        showToast(data.webui?.message || 'Solicitud enviada');
        pollWebuiStartup(20);
    } catch (error) {
        appState.webuiStarting = false;
        showToast(error.message);
    } finally {
        button.disabled = false;
        renderWebuiStatus();
    }
}

async function stopWebui() {
    const label = appState.webui?.generator_short_label || selectedGeneratorLabel(true);

    if (!window.confirm(`Detener ${label}? Si hay una generación en curso se interrumpirá.`)) {
        return;
    }

    const button = qs('#stop-webui');
    button.disabled = true;
    appState.webuiStarting = false;

    try {
        const data = await api('stop-webui', jsonOptions({}));
        appState.webui = data.webui?.status || null;
        appState.settings = data.settings || appState.settings;
        appState.preset = data.preset || appState.preset;
        renderWebuiStatus();
        showToast(data.webui?.message || `${label} detenido`);
    } catch (error) {
        showToast(error.message);
    } finally {
        await refreshWebuiStatus({ silent: true });
    }
}

async function pollWebuiStartup(remaining) {
    if (remaining <= 0) {
        appState.webuiStarting = false;
        renderWebuiStatus();
        return;
    }

    await new Promise((resolve) => window.setTimeout(resolve, 4000));
    const data = await api('webui-status').catch(() => null);

    if (!data) {
        pollWebuiStartup(remaining - 1);
        return;
    }

    appState.webui = data.webui || null;
    appState.preset = data.preset || appState.preset;
    appState.settings = data.settings || appState.settings;
    appState.generators = data.generators || appState.generators;
    appState.dimensions = data.dimension_options || appState.dimensions;
    renderWebuiStatus();

    if (appState.webui?.running) {
        appState.webuiStarting = false;
        renderWebuiStatus();
    } else {
        if (remaining <= 1 && appState.webui?.error && !appState.startupErrorShown) {
            appState.startupErrorShown = true;
            showToast(`${selectedGeneratorLabel(true)} no inició: ${appState.webui.error}`);
        }

        pollWebuiStartup(remaining - 1);
    }
}

async function startGeneration() {
    if (appState.busy) {
        return;
    }

    appState.busy = true;
    stopGenerationStatusPolling();
    appState.loggedStarts.clear();
    appState.loggedRows.clear();
    appState.loggedDone = false;
    setGenerationButtons(true);
    resetProgress();

    const ids = Array.from(appState.selectedIds);
    const includeAll = qs('#include-all').checked;

    try {
        const response = await fetch('api.php?action=generate', jsonOptions({ ids, include_all: includeAll }));

        if (!response.ok || !response.body) {
            const payload = await response.json().catch(() => null);
            throw new Error(payload?.error || response.statusText || 'No se pudo iniciar la generación');
        }

        await consumeGenerationStream(response.body);
    } catch (error) {
        const lostMessage = `Se perdió la conexión con el progreso. ${selectedGeneratorLabel(true)} puede seguir generando; actualiza el estado para comprobarlo.`;
        appendLog(lostMessage, 'is-error');
        appendLog(error.message, 'is-error');
        showToast(lostMessage);
        startGenerationStatusPolling();
    } finally {
        appState.busy = false;
        setGenerationButtons(false);
        await reloadPrompts();
        await refreshWebuiStatus({ silent: true });
    }
}

function setGenerationButtons(disabled) {
    ['#generate-selected', '#start-webui', '#delete-selected', '#mark-pending', '#mark-generated', '#import-prompts-jsonl', '#webui-model', '#generator-select', '#generation-steps'].forEach((selector) => {
        qs(selector).disabled = disabled;
    });
    renderWebuiStatus();
}

async function consumeGenerationStream(body) {
    const reader = body.getReader();
    const decoder = new TextDecoder();
    let buffer = '';

    while (true) {
        const { value, done } = await reader.read();

        if (done) {
            break;
        }

        buffer += decoder.decode(value, { stream: true });
        const lines = buffer.split('\n');
        buffer = lines.pop() || '';

        lines.filter(Boolean).forEach((line) => {
            try {
                handleGenerationEvent(JSON.parse(line));
            } catch (error) {
                appendLog(line, 'is-error');
            }
        });
    }

    if (buffer.trim()) {
        handleGenerationEvent(JSON.parse(buffer));
    }
}

function handleGenerationEvent(event) {
    updateProgressTiming(event);

    if (event.type === 'start') {
        appState.preset = event.preset || appState.preset;
        qs('#progress-summary').textContent = `0 / ${event.total}`;
        appendLog(`${event.generator_label || selectedGeneratorLabel()}: ${event.total} fila${event.total === 1 ? '' : 's'}`);
        return;
    }

    if (event.type === 'row_start') {
        qs('#progress-summary').textContent = `${event.current} / ${event.total}`;

        if (!appState.loggedStarts.has(event.index)) {
            appState.loggedStarts.add(event.index);
            appendLog(`#${event.index}: iniciando`, 'is-ok');
        }

        return;
    }

    if (event.type === 'progress') {
        const percent = Math.round((event.overall_progress || 0) * 100);
        qs('#progress-fill').style.width = `${percent}%`;
        qs('#progress-summary').textContent = `${event.current} / ${event.total}`;
        qs('#progress-phase').textContent = event.phase || 'Generación inicial';
        qs('#progress-step').textContent = event.progress_label
            || (event.steps ? `Paso ${event.step || 0} / ${event.steps}` : (event.textinfo || 'Procesando'));
        return;
    }

    if (event.type === 'row_done') {
        if (!appState.loggedRows.has(event.index)) {
            appState.loggedRows.add(event.index);
            appendLog(
                `#${event.index}: ${event.message}${event.duration_seconds ? ` (${formatDuration(event.duration_seconds)})` : ''}`,
                event.ok ? 'is-ok' : 'is-error',
            );
        }
        return;
    }

    if (event.type === 'error') {
        appendLog(event.message, 'is-error');
        showToast(event.message);
        return;
    }

    if (event.type === 'done') {
        qs('#progress-fill').style.width = '100%';
        qs('#progress-summary').textContent = `${event.total || 0} / ${event.total || 0}`;

        if (!appState.loggedDone) {
            appState.loggedDone = true;
            appendLog(event.message || 'Finalizado', 'is-ok');
        }

        stopGenerationStatusPolling();
    }
}

function resumeGenerationState(state) {
    if (!state || state.type === 'idle') {
        return;
    }

    handleGenerationEvent(state);

    if (state.active) {
        appState.busy = true;
        setGenerationButtons(true);
        startGenerationStatusPolling();
    }
}

function resetProgress() {
    qs('#progress-summary').textContent = '0 / 0';
    qs('#progress-phase').textContent = 'Generación inicial';
    qs('#progress-step').textContent = 'Paso 0 / 0';
    qs('#progress-eta').textContent = 'Restante: --';
    qs('#progress-average').textContent = 'Promedio: --';
    qs('#progress-fill').style.width = '0%';
    qs('#progress-log').innerHTML = '';
    appState.loggedStarts.clear();
    appState.loggedRows.clear();
    appState.loggedDone = false;
}

function updateProgressTiming(event) {
    const total = Number(event.total || 0);
    const eta = Number(event.eta_seconds);
    const average = Number(event.average_seconds);

    qs('#progress-eta').textContent = Number.isFinite(eta)
        ? `Restante: ${formatDuration(eta)}`
        : 'Restante: --';

    qs('#progress-average').textContent = total > 1 && Number.isFinite(average)
        ? `Promedio: ${formatDuration(average)} / img`
        : 'Promedio: --';
}

function formatDuration(seconds) {
    seconds = Math.max(0, Math.round(Number(seconds) || 0));
    const hours = Math.floor(seconds / 3600);
    const minutes = Math.floor((seconds % 3600) / 60);
    const secs = seconds % 60;

    if (hours > 0) {
        return `${hours}h ${String(minutes).padStart(2, '0')}m`;
    }

    if (minutes > 0) {
        return `${minutes}m ${String(secs).padStart(2, '0')}s`;
    }

    return `${secs}s`;
}

function startGenerationStatusPolling() {
    stopGenerationStatusPolling();

    const poll = async () => {
        try {
            const data = await api('generation-status');

            if (data.state && data.state.type !== 'idle') {
                handleGenerationEvent(data.state);
            }

            if (data.state?.active) {
                appState.generationPollTimer = window.setTimeout(poll, 1800);
            } else {
                appState.generationPollTimer = null;
                appState.busy = false;
                setGenerationButtons(false);
                await reloadPrompts();
                await refreshWebuiStatus({ silent: true });
            }
        } catch (error) {
            appendLog(`No se pudo consultar el progreso: ${error.message}`, 'is-error');
            appState.generationPollTimer = window.setTimeout(poll, 3000);
        }
    };

    appState.generationPollTimer = window.setTimeout(poll, 800);
}

function stopGenerationStatusPolling() {
    if (appState.generationPollTimer !== null) {
        window.clearTimeout(appState.generationPollTimer);
        appState.generationPollTimer = null;
    }
}

function appendLog(message, className = '') {
    const log = qs('#progress-log');
    const item = document.createElement('div');
    item.textContent = `[${new Date().toLocaleTimeString()}] ${message}`;

    if (className) {
        item.classList.add(className);
    }

    log.appendChild(item);
    log.scrollTop = log.scrollHeight;

    while (log.children.length > 120) {
        log.removeChild(log.firstChild);
    }
}

async function reloadPrompts() {
    const data = await api('prompts').catch((error) => {
        showToast(error.message);
        return null;
    });

    if (!data) {
        return;
    }

    appState.prompts = data.prompts || [];
    pruneSelection();
    renderPromptTable();
    updateGenerateButtonText();
    qs('#prompt-count').textContent = `${appState.prompts.length} fila${appState.prompts.length === 1 ? '' : 's'}`;
}

function showToast(message) {
    const toast = qs('#toast');
    toast.textContent = message;
    toast.classList.add('is-visible');
    window.clearTimeout(showToast.timer);
    showToast.timer = window.setTimeout(() => toast.classList.remove('is-visible'), 3200);
}
