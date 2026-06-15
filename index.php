<?php

declare(strict_types=1);

require_once __DIR__ . '/app/database.php';

db();
?>
<!doctype html>
<html lang="es">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Batch SD Generator</title>
    <link rel="stylesheet" href="assets/styles.css">
</head>
<body>
    <header class="app-header">
        <div>
            <h1>Batch SD Generator</h1>
            <p>cyberrealistic_v100Redux</p>
        </div>
        <nav class="tabs" aria-label="Vistas">
            <button class="tab-button is-active" type="button" data-view-button="compose">Prompts</button>
            <button class="tab-button" type="button" data-view-button="generate">Generación</button>
            <button class="tab-button" type="button" data-view-button="settings">Configuración</button>
        </nav>
    </header>

    <main class="app-shell">
        <section class="view is-active" id="view-compose" aria-labelledby="compose-title">
            <div class="section-head">
                <h2 id="compose-title">Nuevo prompt</h2>
                <span class="counter" id="prompt-count">0 filas</span>
            </div>

            <form class="prompt-form" id="prompt-form">
                <label class="field">
                    <span>Texto inicial</span>
                    <select id="initial-select" name="initial_id" required></select>
                </label>

                <div class="textarea-grid">
                    <label class="field">
                        <span>Escena</span>
                        <textarea id="scene" name="scene" rows="4"></textarea>
                    </label>
                    <label class="field">
                        <span>Vestuario</span>
                        <textarea id="outfit" name="outfit" rows="4"></textarea>
                    </label>
                    <label class="field">
                        <span>Pose</span>
                        <textarea id="pose" name="pose" rows="4"></textarea>
                    </label>
                    <label class="field">
                        <span>Encuadre</span>
                        <textarea id="framing" name="framing" rows="4"></textarea>
                    </label>
                    <label class="field">
                        <span>Expresión</span>
                        <textarea id="expression" name="expression" rows="4"></textarea>
                    </label>
                </div>

                <div class="form-row">
                    <label class="field">
                        <span>Texto final</span>
                        <select id="final-select" name="final_id" required></select>
                    </label>
                    <label class="field">
                        <span>Prompt negativo</span>
                        <select id="negative-select" name="negative_id" required></select>
                    </label>
                    <label class="field">
                        <span>Relación de aspecto</span>
                        <select id="aspect-ratio" name="aspect_ratio" required>
                            <option value="vertical">Vertical</option>
                            <option value="horizontal">Horizontal</option>
                        </select>
                    </label>
                </div>

                <div class="preview-grid">
                    <div class="preview-box">
                        <span>Prompt</span>
                        <output id="prompt-preview"></output>
                    </div>
                    <div class="preview-box">
                        <span>Negativo</span>
                        <output id="negative-preview"></output>
                    </div>
                </div>

                <div class="actions">
                    <button class="primary-button" type="submit">Guardar</button>
                    <button class="ghost-button" type="button" id="clear-form">Limpiar</button>
                </div>
            </form>
        </section>

        <section class="view" id="view-generate" aria-labelledby="generate-title">
            <div class="section-head">
                <h2 id="generate-title">Generación</h2>
                <span class="status-pill" id="webui-status-pill">Sin conexión</span>
            </div>

            <div class="control-panel">
                <div class="status-grid">
                    <div>
                        <span>API</span>
                        <strong id="webui-api">http://127.0.0.1:7860</strong>
                    </div>
                    <div>
                        <span>Modelo</span>
                        <select id="webui-model" aria-label="Modelo"></select>
                    </div>
                    <div>
                        <span>Salida</span>
                        <strong id="webui-output"></strong>
                    </div>
                    <div>
                        <span>Receta</span>
                        <strong id="generation-preset"></strong>
                        <div class="steps-control">
                            <input id="generation-steps" type="range" min="6" max="50" step="1" value="40" aria-label="Pasos de generación">
                            <output id="generation-steps-value" for="generation-steps">40 pasos</output>
                        </div>
                    </div>
                </div>
                <p class="status-note" id="webui-status-note"></p>

                <div class="actions">
                    <button class="primary-button" type="button" id="start-webui">Iniciar Automatic1111</button>
                    <button class="danger-button" type="button" id="stop-webui" disabled>Detener Automatic1111</button>
                    <button class="ghost-button" type="button" id="refresh-webui">Actualizar</button>
                    <label class="check-field">
                        <input type="checkbox" id="include-all">
                        <span>Usar todas las filas</span>
                    </label>
                </div>
            </div>

            <div class="progress-panel" id="progress-panel">
                <div class="progress-meta">
                    <strong id="progress-summary">0 / 0</strong>
                    <span id="progress-phase">Generación inicial</span>
                    <span id="progress-step">Paso 0 / 0</span>
                    <span id="progress-eta">Restante: --</span>
                    <span id="progress-average">Promedio: --</span>
                </div>
                <div class="progress-track" aria-hidden="true">
                    <div class="progress-fill" id="progress-fill"></div>
                </div>
                <div class="progress-log" id="progress-log"></div>
            </div>

            <div class="table-filter">
                <label class="field search-field">
                    <span>Buscar prompt</span>
                    <input id="prompt-search" type="text" placeholder="Buscar en prompt">
                </label>
                <span class="counter" id="prompt-search-count">0 filas</span>
            </div>

            <div class="table-toolbar">
                <div class="actions">
                    <button class="primary-button" type="button" id="generate-selected">Generar pendientes</button>
                    <button class="ghost-button" type="button" id="select-pending">Seleccionar pendientes</button>
                    <button class="ghost-button" type="button" id="clear-selection">Limpiar selección</button>
                </div>
                <div class="actions">
                    <a class="download-link" href="api.php?action=export-jsonl" id="export-prompts-jsonl">Exportar JSONL</a>
                    <button class="ghost-button" type="button" id="import-prompts-jsonl">Importar JSONL</button>
                    <input class="hidden-file-input" type="file" id="import-prompts-jsonl-file" accept=".jsonl,application/x-ndjson,application/json">
                    <button class="ghost-button" type="button" id="mark-pending">Marcar pendiente</button>
                    <button class="ghost-button" type="button" id="mark-generated">Marcar generada</button>
                    <button class="danger-button" type="button" id="delete-selected">Eliminar</button>
                </div>
            </div>

            <div class="table-wrap">
                <table class="prompt-table">
                    <thead>
                        <tr>
                            <th class="select-col"></th>
                            <th>Index</th>
                            <th>Status</th>
                            <th>Size</th>
                            <th>Inicial</th>
                            <th>Final</th>
                            <th>Negativo</th>
                            <th>Escena</th>
                            <th>Vestuario</th>
                            <th>Pose</th>
                            <th>Encuadre</th>
                            <th>Expresión</th>
                            <th>Prompt</th>
                            <th>Acción</th>
                        </tr>
                    </thead>
                    <tbody id="prompt-table-body"></tbody>
                </table>
            </div>
        </section>

        <section class="view" id="view-settings" aria-labelledby="settings-title">
            <div class="section-head">
                <h2 id="settings-title">Configuración</h2>
                <a class="download-link" href="api.php?action=export-jsonl">Exportar JSONL</a>
            </div>

            <div class="settings-layout">
                <form class="snippet-form" id="snippet-form">
                    <label class="field">
                        <span>Generador</span>
                        <select id="generator-select" required>
                            <option value="a1111">A1111</option>
                            <option value="comfyui">ComfyUI</option>
                        </select>
                    </label>

                    <input type="hidden" id="snippet-id">
                    <label class="field">
                        <span>Tipo</span>
                        <select id="snippet-kind" required>
                            <option value="initial">Texto inicial</option>
                            <option value="final">Texto final</option>
                            <option value="negative">Prompt negativo</option>
                        </select>
                    </label>
                    <label class="field">
                        <span>Nombre</span>
                        <input id="snippet-name" type="text" required>
                    </label>
                    <label class="field">
                        <span>Texto</span>
                        <textarea id="snippet-body" rows="8"></textarea>
                    </label>
                    <div class="actions">
                        <button class="primary-button" type="submit">Guardar texto</button>
                        <button class="ghost-button" type="button" id="reset-snippet">Nuevo</button>
                    </div>
                </form>

                <div class="snippet-lists">
                    <section>
                        <h3>Textos iniciales</h3>
                        <div class="snippet-stack" id="initial-snippets"></div>
                    </section>
                    <section>
                        <h3>Textos finales</h3>
                        <div class="snippet-stack" id="final-snippets"></div>
                    </section>
                    <section>
                        <h3>Prompts negativos</h3>
                        <div class="snippet-stack" id="negative-snippets"></div>
                    </section>
                </div>
            </div>
        </section>
    </main>

    <dialog class="edit-dialog" id="edit-dialog">
        <form class="edit-form" id="edit-form" method="dialog">
            <div class="section-head">
                <h2 id="edit-title">Editar fila</h2>
                <button class="ghost-button compact-button" type="button" id="close-edit">Cerrar</button>
            </div>

            <input type="hidden" id="edit-index">

            <div class="form-row">
                <label class="field">
                    <span>Texto inicial</span>
                    <select id="edit-initial-select" required></select>
                </label>
                <label class="field">
                    <span>Texto final</span>
                    <select id="edit-final-select" required></select>
                </label>
                <label class="field">
                    <span>Prompt negativo</span>
                    <select id="edit-negative-select" required></select>
                </label>
            </div>

            <div class="textarea-grid edit-grid">
                <label class="field">
                    <span>Escena</span>
                    <textarea id="edit-scene" rows="4"></textarea>
                </label>
                <label class="field">
                    <span>Vestuario</span>
                    <textarea id="edit-outfit" rows="4"></textarea>
                </label>
                <label class="field">
                    <span>Pose</span>
                    <textarea id="edit-pose" rows="4"></textarea>
                </label>
                <label class="field">
                    <span>Encuadre</span>
                    <textarea id="edit-framing" rows="4"></textarea>
                </label>
                <label class="field">
                    <span>Expresión</span>
                    <textarea id="edit-expression" rows="4"></textarea>
                </label>
            </div>

            <div class="form-row">
                <label class="field">
                        <span>Relación de aspecto</span>
                        <select id="edit-aspect-ratio" required>
                            <option value="vertical">Vertical</option>
                            <option value="horizontal">Horizontal</option>
                        </select>
                </label>
                <label class="check-field edit-check">
                    <input type="checkbox" id="edit-status">
                    <span>Generada</span>
                </label>
            </div>

            <div class="preview-grid edit-preview-grid">
                <label class="field">
                    <span>Prompt generado</span>
                    <textarea id="edit-prompt" rows="8" readonly></textarea>
                </label>
                <label class="field">
                    <span>Negativo generado</span>
                    <textarea id="edit-negative-prompt" rows="8" readonly></textarea>
                </label>
            </div>

            <div class="actions dialog-actions">
                <button class="primary-button" type="submit">Guardar cambios</button>
                <button class="ghost-button" type="button" id="cancel-edit">Cancelar</button>
            </div>
        </form>
    </dialog>

    <div class="toast" id="toast" role="status" aria-live="polite"></div>
    <script src="assets/app.js" defer></script>
</body>
</html>
