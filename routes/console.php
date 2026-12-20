<?php

use Illuminate\Support\Facades\Schedule;

Schedule::command('profiles:schedule')->everyMinute();
