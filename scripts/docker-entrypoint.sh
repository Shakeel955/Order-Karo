#!/usr/bin/env sh
set -eu

php scripts/migrate-linux.php
php scripts/seed.php

exec apache2-foreground
