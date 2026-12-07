<?php

namespace App\Providers;

use Anthropic\Client;
use App\Assistente\Claude;
use App\Assistente\Gemini;
use App\Assistente\ModeloDeIa;
use App\Models\Passkey;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\ServiceProvider;
use Illuminate\Validation\Rules\Password;
use Laravel\Passkeys\Passkeys;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        // A chave vem da configuração, e não do ambiente direto: com o cache de configuração de
        // produção, o .env não é lido. Sem chave, o cliente existe, mas o assistente fica desligado.
        $this->app->bind(Client::class, fn () => new Client(
            apiKey: (string) config('assistente.chave'),
            requestOptions: ['timeout' => (float) config()->integer('assistente.timeout'), 'maxRetries' => 2],
        ));

        // Quem responde o assistente e escreve a análise: o provedor do .env (IA_PROVEDOR).
        $this->app->bind(ModeloDeIa::class, fn ($app) => config('assistente.provedor') === 'gemini'
            ? $app->make(Gemini::class)
            : $app->make(Claude::class));
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        $this->configureDefaults();

        // A passkey serve para entrar, antes de haver banco aberto: mora no central.
        Passkeys::usePasskeyModel(Passkey::class);
    }

    /**
     * Configure default behaviors for production-ready applications.
     */
    protected function configureDefaults(): void
    {
        Date::use(CarbonImmutable::class);

        DB::prohibitDestructiveCommands(
            app()->isProduction(),
        );

        Password::defaults(fn (): ?Password => app()->isProduction()
            ? Password::min(12)
                ->mixedCase()
                ->letters()
                ->numbers()
                ->symbols()
                ->uncompromised()
            : null,
        );
    }
}
