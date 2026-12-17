<?php

/*
 * This file is part of ernestdefoe/bouncer.
 */

use Flarum\Database\Migration;
use Illuminate\Database\Schema\Blueprint;

// The map's requests per hour, kept a week, for a country's hour of day.
return Migration::createTable('bouncer_map_hours', function (Blueprint $table) {
    $table->dateTime('hour');
    $table->char('country', 2);
    $table->char('class', 1);
    $table->unsignedInteger('hits')->default(0);
    $table->primary(['hour', 'country', 'class']);
});
