<?php

// A shipped migration reads this key. Keep it usable when replaying on a
// fresh database without loading a second copy of the whole configuration.
return [
    'embedded_server' => \App\Support\IDeskEnvironment::embeddedRoles()['hbbs'],
];
