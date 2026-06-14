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

const SNIPPET_KINDS = ['initial', 'final', 'negative'];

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
