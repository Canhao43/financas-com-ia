<?php

use Illuminate\Support\Facades\Schedule;

// De madrugada ninguém está usando o app. withoutOverlapping: um envio lento não encavala
// com o do dia seguinte.
Schedule::command('backup:criar')->dailyAt('03:00')->withoutOverlapping();

// O Meu Pluggy atualiza as conexões uma vez por dia; de manhã cedo, o dia anterior já chegou.
// Cada pessoa com as chaves dela, no banco dela (docs/decisoes/0029).
Schedule::command('openfinance:sincronizar --todos')->dailyAt('06:00')->withoutOverlapping();
