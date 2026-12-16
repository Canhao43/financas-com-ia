<?php

use Illuminate\Support\Facades\Schedule;

// De madrugada ninguém está usando o app. withoutOverlapping: um envio lento não encavala
// com o do dia seguinte.
Schedule::command('backup:criar')->dailyAt('03:00')->withoutOverlapping();

// O Meu Pluggy atualiza cada conexão uma vez por dia, perto do meio-dia (de 11h30 a 15h15 nas
// conexões dele, em dezembro de 2026). Às 16h30 a atualização do dia já chegou; às 6h, o app
// ficava um dia atrás. Cada pessoa com as chaves dela, no banco dela (docs/decisoes/0029).
Schedule::command('openfinance:sincronizar --todos')->dailyAt('16:30')->withoutOverlapping();
