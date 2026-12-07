<?php

namespace Tests\Feature;

use Tests\TestCase;

/**
 * Em produção, o app fica atrás do "tailscale serve", que atende o HTTPS e repassa pela rede do
 * Docker (docs/decisoes/0030). O app precisa saber que o pedido veio por HTTPS, em que nome e de
 * que aparelho. Sem isso, os endereços que ele gera saem com http://, e o limite de tentativas de
 * login conta todo mundo como um aparelho só.
 */
class AtrasDoTailscaleTest extends TestCase
{
    /** @var array<string, string> o que o "tailscale serve" manda junto com o pedido */
    private const array CABECALHOS = [
        'X-Forwarded-Proto' => 'https',
        'X-Forwarded-Host' => 'financas.exemplo.ts.net',
        'X-Forwarded-For' => '100.64.0.7',
    ];

    public function test_pela_rede_do_docker_o_app_sabe_que_veio_por_https_em_que_nome_e_de_quem(): void
    {
        $this->withServerVariables(['REMOTE_ADDR' => '172.18.0.1'])
            ->withHeaders(self::CABECALHOS)
            ->get('/login')
            ->assertOk();

        $this->assertTrue(request()->isSecure());
        $this->assertSame('https://financas.exemplo.ts.net/dashboard', url('/dashboard'));
        $this->assertSame('100.64.0.7', request()->ip());
    }

    public function test_de_endereco_publico_os_cabecalhos_nao_valem(): void
    {
        $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.9'])
            ->withHeaders(self::CABECALHOS)
            ->get('/login')
            ->assertOk();

        $this->assertFalse(request()->isSecure());
        $this->assertStringNotContainsString('exemplo.ts.net', url('/dashboard'));
        $this->assertSame('203.0.113.9', request()->ip());
    }
}
