<?php

/*
 * This file is part of ernestdefoe/bouncer.
 */

use Flarum\Database\Migration;
use Illuminate\Database\Schema\Blueprint;

// Recognised bots' requests per day, by country, for a country's busiest crawlers.
return Migration::createTable('bouncer_map_bots', function (Blueprint $table) {
    $table->date('day');
    $table->char('country', 2);
    $table->string('bot', 48);
    $table->unsignedInteger('hits')->default(0);
    $table->primary(['day', 'country', 'bot']);
});
