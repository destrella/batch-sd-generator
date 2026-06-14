<?php

declare(strict_types=1);

define('APP_ROOT', dirname(__DIR__));
define('DATA_DIR', APP_ROOT . '/data');
define('DB_PATH', DATA_DIR . '/batch_sd_generator.sqlite');
define('WEBUI_DIR', '/Users/destrella/stable-diffusion-webui');
define('WEBUI_API_BASE', 'http://127.0.0.1:7860');
define('WEBUI_PORT', 7860);
define('WEBUI_LOG', DATA_DIR . '/stable-diffusion-webui.log');
define('WEBUI_PID_FILE', DATA_DIR . '/stable-diffusion-webui.pid');
define('MODEL_CHECKPOINT', 'cyberrealistic_v100Redux');
define('APP_SETTINGS_PATH', DATA_DIR . '/app-settings.json');

define('COMFYUI_DIR', '/Users/destrella/ComfyUI');
define('COMFYUI_RUNTIME_DIR', '/Applications/ComfyUI.app/Contents/Resources/ComfyUI');
define('COMFYUI_FRONTEND_ROOT', COMFYUI_RUNTIME_DIR . '/web_custom_versions/desktop_app');
define('COMFYUI_OUTPUT_DIR', '/Users/destrella/Sites/dam/imgs/ComfyUI');
define('COMFYUI_PYTHON', COMFYUI_DIR . '/.venv/bin/python');
define('COMFYUI_API_BASE', 'http://127.0.0.1:8000');
define('COMFYUI_PORT', 8000);
define('COMFYUI_LOG', DATA_DIR . '/comfyui.log');
define('COMFYUI_PID_FILE', DATA_DIR . '/comfyui.pid');
define('COMFYUI_MODEL_CHECKPOINT', 'cyberrealistic_v100Redux.safetensors');
define('COMFYUI_UPSCALER_MODEL', 'RealESRGAN_x4plus.pth');

const SNIPPET_KINDS = ['initial', 'final', 'negative'];
const GENERATOR_KEYS = ['a1111', 'comfyui'];

const GENERATORS = [
    'a1111' => [
        'label' => 'Automatic1111',
        'short_label' => 'A1111',
    ],
    'comfyui' => [
        'label' => 'ComfyUI',
        'short_label' => 'ComfyUI',
    ],
];

const GENERATION_PRESET = [
    'steps' => 40,
    'sampler_name' => 'DPM++ 2M',
    'scheduler' => 'Karras',
    'cfg_scale' => 7.0,
    'denoising_strength' => 0.38,
    'hr_scale' => 2.0,
    'hr_upscaler' => 'R-ESRGAN 4x+',
    'hr_second_pass_steps' => 20,
];
