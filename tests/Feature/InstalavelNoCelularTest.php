<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Tests\TestCase;

class InstalavelNoCelularTest extends TestCase
{
    use RefreshDatabase;

    public function test_toda_pagina_aponta_o_manifest_e_a_cor_da_barra(): void
    {
        $this->withoutVite()->get(route('login'))
            ->assertOk()
            ->assertSee('<link rel="manifest" href="/manifest.webmanifest">', false)
            ->assertSee('<meta name="theme-color" content="#ffffff" media="(prefers-color-scheme: light)">', false)
            ->assertSee('<meta name="theme-color" content="#0a0a0a" media="(prefers-color-scheme: dark)">', false);
    }

    public function test_o_manifest_abre_o_app_sem_a_barra_do_navegador_e_no_painel(): void
    {
        $manifest = $this->manifest();

        $this->assertSame('standalone', $manifest['display']);
        $this->assertSame('/dashboard', $manifest['start_url']);
        $this->assertSame('/', $manifest['scope']);
        $this->assertSame('Finanças', $manifest['short_name']);
    }

    public function test_os_icones_do_manifest_existem_no_tamanho_que_ele_diz(): void
    {
        $icones = $this->manifest()['icons'];

        // O Chrome exige 192 e 512; o "maskable" é o que o Android recorta no formato do aparelho.
        $this->assertEqualsCanonicalizing(
            ['192x192 any', '512x512 any', '512x512 maskable'],
            array_map(fn (array $i): string => "{$i['sizes']} {$i['purpose']}", $icones),
        );

        foreach ([...$icones, ['src' => '/apple-touch-icon.png', 'sizes' => '180x180']] as $icone) {
            $arquivo = public_path(ltrim($icone['src'], '/'));
            $this->assertFileExists($arquivo);

            [$largura, $altura] = getimagesize($arquivo) ?: [0, 0];
            $this->assertSame($icone['sizes'], "{$largura}x{$altura}", $icone['src']);
        }
    }

    public function test_nao_ha_service_worker_guardando_pagina_no_celular(): void
    {
        $registra = collect(File::allFiles(resource_path('js')))
            ->filter(fn ($arquivo): bool => str_contains($arquivo->getContents(), 'serviceWorker'))
            ->map(fn ($arquivo): string => $arquivo->getRelativePathname())
            ->values()
            ->all();

        $this->assertSame([], $registra);
        $this->assertFileDoesNotExist(public_path('sw.js'));
        $this->assertFileDoesNotExist(public_path('service-worker.js'));
    }

    /**
     * @return array<string, mixed>
     */
    private function manifest(): array
    {
        return json_decode(File::get(public_path('manifest.webmanifest')), true, flags: JSON_THROW_ON_ERROR);
    }
}
