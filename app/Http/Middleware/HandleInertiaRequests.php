<?php

namespace App\Http\Middleware;

use App\Assistente\ModeloDeIa;
use Illuminate\Http\Request;
use Inertia\Middleware;

class HandleInertiaRequests extends Middleware
{
    /**
     * The root template that's loaded on the first page visit.
     *
     * @see https://inertiajs.com/server-side-setup#root-template
     *
     * @var string
     */
    protected $rootView = 'app';

    /**
     * Determines the current asset version.
     *
     * @see https://inertiajs.com/asset-versioning
     */
    public function version(Request $request): ?string
    {
        return parent::version($request);
    }

    /**
     * Define the props that are shared by default.
     *
     * @see https://inertiajs.com/shared-data
     *
     * @return array<string, mixed>
     */
    public function share(Request $request): array
    {
        return [
            ...parent::share($request),
            'name' => config('app.name'),
            'auth' => [
                'user' => $request->user(),
            ],
            // Quem responde o assistente e escreve a análise, para a tela dizer o nome certo. Com a
            // IA desligada para a pessoa, o menu e o cartão da análise somem.
            'ia' => fn () => [
                'ligada' => $request->user()?->ia_ligada === true,
                'nome' => app(ModeloDeIa::class)->nome(),
                'chaveQueFalta' => app(ModeloDeIa::class)->chaveQueFalta(),
            ],
            'sidebarOpen' => ! $request->hasCookie('sidebar_state') || $request->cookie('sidebar_state') === 'true',
        ];
    }
}
