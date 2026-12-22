<?php

use Acre\MigracaoSimaed\Carga\DeParaSimaed;
use Acre\MigracaoSimaed\Carga\Etapas\AnosLetivos;
use Acre\MigracaoSimaed\Carga\Etapas\Escolas;
use Acre\MigracaoSimaed\Carga\Etapas\EtapasDeEnsino;
use Acre\MigracaoSimaed\Carga\Etapas\Turmas;
use Acre\MigracaoSimaed\Carga\Etapas\Turnos;
use Acre\MigracaoSimaed\Carga\ExecutorDeCarga;
use Acre\MigracaoSimaed\Conferencia\Conferencia;
use Carbon\CarbonImmutable;
use Database\Factories\LegacyInstitutionFactory;
use Database\Factories\LegacyUserFactory;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

require_once __DIR__ . '/../apoio.php';

uses(TestCase::class, DatabaseTransactions::class);

function extracaoDeCalendarioETurmas(): void
{
    acreSimaedExtracao('turno', ['turno_id', 'nome'], [['1', 'MANHÃ'], ['3', 'TARDE'], ['5', 'NOITE']]);

    acreSimaedExtracao('etapa', ['etapa_id', 'nome', 'nivel_id', 'nivel', 'tipo_ensino_id', 'tipo_ensino', 'etapa_censo_codigo', 'ordem', 'ultima_etapa', 'idade_minima', 'idade_maxima'], [
        ['205', '1º Ano', '4', 'ENSINO FUNDAMENTAL', '1', 'ENSINO REGULAR', '14', '1', '0', null, null],
        ['206', '2º Ano', '4', 'ENSINO FUNDAMENTAL', '1', 'ENSINO REGULAR', '15', '2', '0', null, null],
        ['286', '1ª ETAPA', '37', '3º SEGMENTO - EM - REGULAR', '2', 'EJA', '71', '1', '1', null, null],
    ]);

    acreSimaedExtracao('instituicao', ['instituicao_id', 'instituicao_superior_id', 'tipo', 'nome', 'municipio'], [
        ['100', null, 'Escola', 'ESCOLA A', 'Rio Branco'],
        ['103', null, 'Escola', 'ESCOLA B', 'Rio Branco'],
    ]);

    acreSimaedExtracao('escola', ['escola_id', 'codigo_inep', 'nome', 'situacao_codigo', 'email', 'latitude', 'longitude', 'localizacao_diferenciada_codigo', 'educacao_indigena'], [
        ['100', '12000100', 'ESCOLA A', '1', null, null, null, null, '0'],
        ['103', '12000103', 'ESCOLA B', '1', null, null, null, null, '0'],
    ]);

    acreSimaedExtracao('periodo_letivo', ['periodo_id', 'nome', 'ano_letivo', 'data_inicio', 'data_termino', 'dias_letivos', 'encerrado'], [
        ['5464', 'PERÍODO LETIVO - 2025', '2025', '2025-02-10', '2025-12-23', '200', '0'],
        ['5468', '1º SEMESTRE - 2025', '2025', '2025-02-03', '2025-07-31', '100', '0'],
        ['5470', '2º SEMESTRE - 2025', '2025', '2025-08-04', '2025-12-31', '100', '0'],
        ['9000', 'PERÍODO LETIVO - 2024', '2024', '2024-02-05', '2024-12-20', '200', '1'],
    ]);

    $colunasTurma = ['turma_id', 'escola_id', 'periodo_id', 'ano_letivo', 'nome', 'turno_id', 'capacidade', 'tipo_atendimento_codigo', 'hora_inicio', 'hora_fim',
        'segunda', 'terca', 'quarta', 'quinta', 'sexta', 'sabado', 'domingo'];
    $semana = ['1', '1', '1', '1', '1', '0', '0'];

    acreSimaedExtracao('turma', $colunasTurma, [
        ['1001', '100', '5464', '2025', '1º ANO A', '1', '35', '0', '07:00', '11:30', ...$semana],
        ['1002', '100', '5464', '2025', 'MULTI 1º E 2º', '3', '25', '0', '13:00', '17:30', ...$semana],
        ['1003', '100', '5468', '2025', 'EJA PRISIONAL', '5', '30', '3', '19:00', '22:30', ...$semana],
        ['1004', '103', '5468', '2025', 'EJA 1º SEMESTRE', '5', '30', '0', null, null, ...$semana],
        ['1005', '103', '5470', '2025', 'EJA 2º SEMESTRE', '5', '30', '0', null, null, ...$semana],
        ['1006', '999', '5464', '2025', 'ESCOLA NÃO CARREGADA', '1', '30', '0', null, null, ...$semana],
        ['1007', '100', '5464', '2025', 'SEM ETAPA', '1', '30', '0', null, null, ...$semana],
        ['1008', '100', '9000', '2024', '1º ANO A 2024', '1', '35', '0', null, null, ...$semana],
        // Exceção: uma turma do fundamental em período semestral.
        ['1009', '100', '5468', '2025', '1º ANO SEMESTRAL', '1', '35', '0', null, null, ...$semana],
    ]);

    acreSimaedExtracao('turma_etapa', ['turma_id', 'etapa_id'], [
        ['1001', '205'],
        ['1002', '206'],
        ['1002', '205'],
        ['1003', '286'],
        ['1004', '286'],
        ['1005', '286'],
        ['1006', '205'],
        ['1008', '205'],
        ['1009', '205'],
    ]);
}

beforeEach(function () {
    $instituicao = LegacyInstitutionFactory::new()->current()->getKey();
    $usuario = LegacyUserFactory::new()->current()->getKey();

    config([
        'migracao-simaed.etapas' => [Turnos::class, EtapasDeEnsino::class, Escolas::class, AnosLetivos::class, Turmas::class],
        'migracao-simaed.instituicao_id' => $instituicao,
        'migracao-simaed.usuario_id' => $usuario,
    ]);

    // O banco de testes não tem os dados iniciais: garante turnos, módulos e
    // tipo de turma.
    DB::table('pmieducar.turma_turno')->insertOrIgnore([
        ['id' => 1, 'nome' => 'Matutino', 'ativo' => 1],
        ['id' => 2, 'nome' => 'Vespertino', 'ativo' => 1],
        ['id' => 3, 'nome' => 'Noturno', 'ativo' => 1],
        ['id' => 4, 'nome' => 'Integral', 'ativo' => 1],
    ]);

    foreach (['Bimestre' => 4, 'Semestre' => 2] as $nome => $etapas) {
        if (!DB::table('pmieducar.modulo')->where('ref_cod_instituicao', $instituicao)->where('nm_tipo', $nome)->exists()) {
            DB::table('pmieducar.modulo')->insert([
                'nm_tipo' => $nome, 'num_etapas' => $etapas, 'ref_cod_instituicao' => $instituicao,
                'ref_usuario_cad' => $usuario, 'data_cadastro' => now(), 'ativo' => 1,
            ]);
        }
    }

    if (!DB::table('pmieducar.turma_tipo')->where('nm_tipo', 'Regular')->exists()) {
        DB::table('pmieducar.turma_tipo')->insert([
            'nm_tipo' => 'Regular', 'sgl_tipo' => 'REG', 'ref_cod_instituicao' => $instituicao,
            'ref_usuario_cad' => $usuario, 'data_cadastro' => now(), 'ativo' => 1,
        ]);
    }

    extracaoDeCalendarioETurmas();
});

it('carrega anos letivos e turmas, com as rejeições esperadas e conferência sem diferença', function () {
    $resultados = collect(app(ExecutorDeCarga::class)->executar())->keyBy('etapa');

    expect([$resultados['anos_letivos']->status, $resultados['anos_letivos']->lidas, $resultados['anos_letivos']->gravadas, $resultados['anos_letivos']->rejeitadas])
        ->toBe(['concluida', 4, 3, 1])
        ->and([$resultados['turmas']->status, $resultados['turmas']->lidas, $resultados['turmas']->gravadas, $resultados['turmas']->rejeitadas])
        ->toBe(['concluida', 9, 7, 2]);

    foreach (app(Conferencia::class)->executar() as $linha) {
        expect($linha['diferenca'])->toBe(0, "Diferença na etapa {$linha['etapa']}");
    }
});

it('divide o período anual em quatro bimestres e marca o ano encerrado como finalizado', function () {
    app(ExecutorDeCarga::class)->executar();
    $dePara = app(DeParaSimaed::class);

    $ano2025 = $dePara->buscar('ano_letivo', '100:2025');
    $modulos = DB::table('pmieducar.ano_letivo_modulo')->where('escola_ano_letivo_id', $ano2025)->orderBy('sequencial')
        ->get(['sequencial', 'data_inicio', 'data_fim', 'dias_letivos']);

    expect($modulos)->toHaveCount(4)
        ->and($modulos->first()->data_inicio)->toBe('2025-02-10')
        ->and($modulos->last()->data_fim)->toBe('2025-12-23')
        ->and($modulos->pluck('dias_letivos')->sum())->toBe(200)
        ->and(DB::table('pmieducar.escola_ano_letivo')->where('id', $ano2025)->value('andamento'))->toBe(1)
        ->and(DB::table('pmieducar.escola_ano_letivo')->where('id', $dePara->buscar('ano_letivo', '100:2024'))->value('andamento'))->toBe(2);

    // Cada bimestre começa no dia seguinte ao fim do anterior.
    foreach ($modulos->slice(1)->values() as $i => $modulo) {
        expect(CarbonImmutable::parse($modulos[$i]->data_fim)->addDay()->toDateString())->toBe($modulo->data_inicio);
    }
});

it('usa os semestres como módulos da escola que só tem turmas semestrais', function () {
    app(ExecutorDeCarga::class)->executar();

    $modulos = DB::table('pmieducar.ano_letivo_modulo')
        ->where('escola_ano_letivo_id', app(DeParaSimaed::class)->buscar('ano_letivo', '103:2025'))
        ->orderBy('sequencial')
        ->get(['data_inicio', 'data_fim', 'dias_letivos'])
        ->map(fn ($m) => (array) $m)
        ->all();

    expect($modulos)->toBe([
        ['data_inicio' => '2025-02-03', 'data_fim' => '2025-07-31', 'dias_letivos' => 100],
        ['data_inicio' => '2025-08-04', 'data_fim' => '2025-12-31', 'dias_letivos' => 100],
    ]);
});

it('grava a turma comum e a multisseriada com séries, turno e dias da semana', function () {
    app(ExecutorDeCarga::class)->executar();
    $dePara = app(DeParaSimaed::class);

    $comum = DB::table('pmieducar.turma')->where('cod_turma', $dePara->buscar('turma', 1001))->first();
    $multi = DB::table('pmieducar.turma')->where('cod_turma', $dePara->buscar('turma', 1002))->first();

    expect([$comum->nm_turma, $comum->ano, $comum->max_aluno, $comum->multiseriada, $comum->turma_turno_id, $comum->dias_semana, $comum->tipo_atendimento, $comum->hora_inicial])
        ->toBe(['1º ANO A', 2025, 35, 0, 1, '{2,3,4,5,6}', '{0}', '07:00:00'])
        ->and($comum->ref_ref_cod_serie)->toBe($dePara->buscar('etapa', 205))
        ->and($comum->ref_cod_curso)->toBe($dePara->buscar('curso', 4))
        ->and($multi->multiseriada)->toBe(1)
        ->and($multi->ref_ref_cod_serie)->toBe($dePara->buscar('etapa', 205))
        ->and(DB::table('pmieducar.turma_serie')->where('turma_id', $multi->cod_turma)->orderBy('serie_id')->pluck('serie_id')->all())
        ->toBe([$dePara->buscar('etapa', 205), $dePara->buscar('etapa', 206)])
        ->and(DB::table('pmieducar.turma_serie')->where('turma_id', $comum->cod_turma)->count())->toBe(0)
        ->and(DB::table('pmieducar.turma_modulo')->where('ref_cod_turma', $comum->cod_turma)->count())->toBe(0);
});

it('tira do padrão do ano escolar o curso com turmas semestrais e dá módulos a cada turma dele', function () {
    app(ExecutorDeCarga::class)->executar();
    $dePara = app(DeParaSimaed::class);

    $prisional = DB::table('pmieducar.turma')->where('cod_turma', $dePara->buscar('turma', 1003))->first();
    $modulos = DB::table('pmieducar.turma_modulo')->where('ref_cod_turma', $prisional->cod_turma)->orderBy('sequencial')->get();

    expect($prisional->local_funcionamento_diferenciado)->toBe(3)
        ->and($prisional->tipo_atendimento)->toBe('{0}')
        ->and(DB::table('pmieducar.curso')->where('cod_curso', $dePara->buscar('curso', 37))->value('padrao_ano_escolar'))->toBe(0)
        ->and(DB::table('pmieducar.curso')->where('cod_curso', $dePara->buscar('curso', 4))->value('padrao_ano_escolar'))->toBe(1)
        ->and($modulos)->toHaveCount(2)
        ->and([$modulos[0]->data_inicio, $modulos[1]->data_fim])->toBe(['2025-02-03', '2025-07-31'])
        ->and(DB::table('pmieducar.turma_modulo')->where('ref_cod_turma', $dePara->buscar('turma', 1005))->min('data_inicio'))->toBe('2025-08-04');
});

it('mantém no padrão o curso com poucas turmas em período próprio', function () {
    app(ExecutorDeCarga::class)->executar();
    $dePara = app(DeParaSimaed::class);

    // Uma turma semestral entre três do fundamental em 2025 e uma de 2024.
    expect(DB::table('pmieducar.curso')->where('cod_curso', $dePara->buscar('curso', 4))->value('padrao_ano_escolar'))->toBe(1)
        ->and(DB::table('pmieducar.turma_modulo')->where('ref_cod_turma', $dePara->buscar('turma', 1009))->count())->toBe(0);
});

it('devolve ao padrão o curso marcado numa carga anterior e apaga os módulos das turmas dele', function () {
    $dePara = app(DeParaSimaed::class);

    // Com proporção 0, qualquer turma em período próprio tira o curso do padrão.
    config(['migracao-simaed.proporcao_turmas_proprias' => 0]);
    app(ExecutorDeCarga::class)->executar();

    expect(DB::table('pmieducar.curso')->where('cod_curso', $dePara->buscar('curso', 4))->value('padrao_ano_escolar'))->toBe(0)
        ->and(DB::table('pmieducar.turma_modulo')->where('ref_cod_turma', $dePara->buscar('turma', 1001))->count())->toBe(4);

    config(['migracao-simaed.proporcao_turmas_proprias' => 0.5]);
    app(ExecutorDeCarga::class)->executar(['turmas']);

    expect(DB::table('pmieducar.curso')->where('cod_curso', $dePara->buscar('curso', 4))->value('padrao_ano_escolar'))->toBe(1)
        ->and(DB::table('pmieducar.turma_modulo')->where('ref_cod_turma', $dePara->buscar('turma', 1001))->count())->toBe(0);
});

it('não duplica nada quando a carga roda de novo', function () {
    app(ExecutorDeCarga::class)->executar();

    $contar = fn () => [
        DB::table('pmieducar.escola_ano_letivo')->count(),
        DB::table('pmieducar.ano_letivo_modulo')->count(),
        DB::table('pmieducar.turma')->count(),
        DB::table('pmieducar.turma_serie')->count(),
        DB::table('pmieducar.turma_modulo')->count(),
    ];

    $antes = $contar();
    $resultados = app(ExecutorDeCarga::class)->executar();

    expect($contar())->toBe($antes)
        ->and(collect($resultados)->every(fn ($r) => $r->status === ExecutorDeCarga::CONCLUIDA))->toBeTrue();
});
