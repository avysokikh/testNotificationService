<?php

if (! function_exists('integrationServicesAvailable')) {
    function integrationServicesAvailable(): bool
    {
        return env('RUN_INTEGRATION_TESTS', false) === true
            || env('RUN_INTEGRATION_TESTS', false) === 'true';
    }
}
