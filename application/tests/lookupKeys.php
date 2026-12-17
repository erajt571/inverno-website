<?php

// Synthetic LOOKUP_KEYS for the isolated test database only, derived from public labels
// so test.sh and the browser harnesses share them. Never a production value.
return implode(',', array_map(fn (int $v) => "$v:base64:".base64_encode(hash('sha256', "inverno synthetic test lookup key $v", true)), [1, 2, 3, 4]));
