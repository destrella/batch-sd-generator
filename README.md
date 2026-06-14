# Batch SD Generator

Proyecto local PHP + SQLite para construir prompts por palabras clave y generarlos en Automatic1111 con `cyberrealistic_v100Redux`.

## Rutas

- UI local: `http://php.local/batch-sd-generator/`
- SQLite: `data/batch_sd_generator.sqlite`
- Log de arranque de Automatic1111: `data/stable-diffusion-webui.log`
- Exportación JSONL: `api.php?action=export-jsonl`
- Importación JSONL: `api.php?action=import-jsonl`

## Generación

La app llama a `http://127.0.0.1:7860/sdapi/v1/txt2img` con `save_images: true` y `send_images: false`. Las imágenes se guardan por Automatic1111 en la carpeta configurada para txt2img, conservando el infotext/metadatos que genera la propia Web UI.

La base SQLite es estado local de trabajo y queda fuera de Git.
