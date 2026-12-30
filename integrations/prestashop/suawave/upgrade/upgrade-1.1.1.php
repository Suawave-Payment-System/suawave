<?php

if (!defined('_PS_VERSION_')) {
    exit;
}

function upgrade_module_1_1_1($module)
{
    \Suawave\PrestashopRuntime::ensureSchema();
    return true;
}
