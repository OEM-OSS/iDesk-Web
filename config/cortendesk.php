<?php

// A shipped migration reads this key. Keep it usable when replaying on a
// fresh database without loading a second copy of the whole configuration.
return [
    'embedded_server' => filter_var(\App\Support\IDeskEnvironment::get('EMBEDDED_SERVER', false), FILTER_VALIDATE_BOOL),
];
