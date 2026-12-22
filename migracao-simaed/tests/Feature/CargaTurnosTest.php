<?php

use Acre\MigracaoSimaed\Carga\Etapas\Turnos;
use Acre\MigracaoSimaed\Carga\ExecutorDeCarga;
use Acre\MigracaoSimaed\Conferencia\Conferencia;
use Acre\MigracaoSimaed\Staging\CarregadorStaging;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

uses(TestCase::class, DatabaseTransactions::class);

/**
 * Monta uma extração falsa da view integracao.turno, no formato do bcp.
 */
function extracaoDeTurnos(): string
{
    $diretorio = sys_get_temp_dir() . '/acre-simaed-' . bin2hex(random_bytes(4));
    mkdir($diretorio);

    file_put_contents("{$diretorio}/turno.cols", "turno_id\tint\nnome\tvarchar\nhorario_inicio\tvarchar\nhorario_termino\tvarchar\n");

    $linhas = [
        ['1', 'Manhã', '07:00', '11:30'],
        ['3', 'Tarde', '13:00', '17:30'],
        ['5', 'Noite', '19:00', '22:30'],
        ['7', 'Integral', '07:00', '17:00'],
        ['8', 'Intermediário', '', ''],
        ['9', 'Intermediário 2', "\0", "\0"],
    ];

    $dados = implode('', array_map(fn ($linha) => implode("\x1F", $linha) . "\x1E", $linhas));
    file_put_contents("{$diretorio}/turno.dat", $dados);

    return $diretorio;
}

beforeEach(function () {
    config(['migracao-simaed.etapas' => [Turnos::class]]);

    // O banco de testes não tem os dados iniciais: garante os turnos padrão.
    DB::table('pmieducar.turma_turno')->insertOrIgnore([
        ['id' => 1, 'nome' => 'Matutino', 'ativo' => 1],
        ['id' => 2, 'nome' => 'Vespertino', 'ativo' => 1],
        ['id' => 3, 'nome' => 'Noturno', 'ativo' => 1],
        ['id' => 4, 'nome' => 'Integral', 'ativo' => 1],
    ]);
});

it('rejeita o turno quando o destino não existe no i-Educar', function () {
    config(['migracao-simaed.turnos' => [1 => 99]]);
    app(CarregadorStaging::class)->carregar('turno', extracaoDeTurnos());

    [$resultado] = app(ExecutorDeCarga::class)->executar(['turnos']);

    expect($resultado->gravadas)->toBe(0)
        ->and($resultado->rejeitadas)->toBe(6)
        ->and(DB::table('acre.carga_rejeicao')->where('carga_id', $resultado->cargaId)->where('id_simaed', '1')->value('motivo'))
        ->toContain('não existe em pmieducar.turma_turno');
});

it('carrega a área intermediária, registra o de-para e rejeita turnos sem equivalente', function () {
    $linhas = app(CarregadorStaging::class)->carregar('turno', extracaoDeTurnos());

    expect($linhas)->toBe(6)
        ->and(DB::table('simaed.turno')->whereNull('horario_inicio')->count())->toBe(1)
        ->and(DB::table('simaed.turno')->where('horario_inicio', '')->count())->toBe(1);

    [$resultado] = app(ExecutorDeCarga::class)->executar(['turnos']);

    expect($resultado->status)->toBe(ExecutorDeCarga::CONCLUIDA)
        ->and($resultado->lidas)->toBe(6)
        ->and($resultado->gravadas)->toBe(4)
        ->and($resultado->rejeitadas)->toBe(2);

    $dePara = DB::table('acre.de_para_simaed')
        ->where('entidade', 'turno')
        ->orderBy('id_simaed')
        ->pluck('id_ieducar', 'id_simaed')
        ->map(fn ($id) => (int) $id)
        ->all();

    expect($dePara)->toBe(['1' => 1, '3' => 2, '5' => 3, '7' => 4]);

    $rejeitados = DB::table('acre.carga_rejeicao')
        ->where('carga_id', $resultado->cargaId)
        ->orderBy('id_simaed')
        ->pluck('id_simaed')
        ->all();

    expect($rejeitados)->toBe(['8', '9']);

    [$conferencia] = app(Conferencia::class)->executar();

    expect($conferencia)->toMatchArray([
        'etapa' => 'turnos',
        'staging' => 6,
        'de_para' => 4,
        'rejeicoes' => 2,
        'diferenca' => 0,
    ]);
});

it('não duplica o de-para quando a carga roda de novo', function () {
    app(CarregadorStaging::class)->carregar('turno', extracaoDeTurnos());

    app(ExecutorDeCarga::class)->executar(['turnos']);
    [$segunda] = app(ExecutorDeCarga::class)->executar(['turnos']);

    expect($segunda->status)->toBe(ExecutorDeCarga::CONCLUIDA)
        ->and(DB::table('acre.de_para_simaed')->where('entidade', 'turno')->count())->toBe(4)
        ->and(DB::table('acre.de_para_simaed')->where('entidade', 'turno')->distinct()->pluck('carga_id')->map(fn ($id) => (int) $id)->all())
        ->toBe([$segunda->cargaId]);
});

it('registra a falha e explica o que fazer quando a área intermediária não foi carregada', function () {
    DB::statement('DROP TABLE IF EXISTS simaed.turno');

    [$resultado] = app(ExecutorDeCarga::class)->executar(['turnos']);

    expect($resultado->falhou())->toBeTrue()
        ->and($resultado->mensagem)->toContain('acre:simaed:staging turno')
        ->and(DB::table('acre.carga_simaed')->where('id', $resultado->cargaId)->value('status'))->toBe(ExecutorDeCarga::FALHOU);
});

it('recusa uma etapa desconhecida', function () {
    app(ExecutorDeCarga::class)->executar(['matriculas']);
})->throws(InvalidArgumentException::class, 'Etapa desconhecida: matriculas');

it('recusa nomes de view que não são identificadores simples', function () {
    app(CarregadorStaging::class)->carregar('turno; drop table x', sys_get_temp_dir());
})->throws(InvalidArgumentException::class);
