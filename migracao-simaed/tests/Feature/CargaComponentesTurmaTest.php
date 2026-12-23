<?php

use Acre\MigracaoSimaed\Carga\DeParaSimaed;
use Acre\MigracaoSimaed\Carga\Etapas\AnosLetivos;
use Acre\MigracaoSimaed\Carga\Etapas\ComponentesTurma;
use Acre\MigracaoSimaed\Carga\Etapas\Disciplinas;
use Acre\MigracaoSimaed\Carga\Etapas\Escolas;
use Acre\MigracaoSimaed\Carga\Etapas\EtapasDeEnsino;
use Acre\MigracaoSimaed\Carga\Etapas\Turmas;
use Acre\MigracaoSimaed\Carga\Etapas\Turnos;
use Acre\MigracaoSimaed\Carga\ExecutorDeCarga;
use Acre\MigracaoSimaed\Conferencia\Conferencia;
use Database\Factories\LegacyInstitutionFactory;
use Database\Factories\LegacyUserFactory;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

require_once __DIR__ . '/../apoio.php';

uses(TestCase::class, DatabaseTransactions::class);

function extracaoDeComponentesDaTurma(): void
{
    acreSimaedExtracao('turno', ['turno_id', 'nome'], [['1', 'MANHÃ']]);

    acreSimaedExtracao('etapa', ['etapa_id', 'nome', 'nivel_id', 'nivel', 'tipo_ensino_id', 'tipo_ensino', 'etapa_censo_codigo', 'ordem', 'ultima_etapa', 'idade_minima', 'idade_maxima'], [
        ['205', '1º Ano', '4', 'ENSINO FUNDAMENTAL', '1', 'ENSINO REGULAR', '14', '1', '0', null, null],
        ['206', '2º Ano', '4', 'ENSINO FUNDAMENTAL', '1', 'ENSINO REGULAR', '15', '2', '0', null, null],
        ['300', '3º Ano', '4', 'ENSINO FUNDAMENTAL', '1', 'ENSINO REGULAR', '16', '3', '0', null, null],
    ]);

    acreSimaedExtracao('disciplina', ['disciplina_id', 'nome', 'sigla', 'disciplina_censo_codigo'], [
        ['241', 'MATEMÁTICA', 'MAT', '3'],
        ['244', 'LÍNGUA PORTUGUESA', 'LP', '6'],
        ['261', 'OUTRAS', 'OUT', '99'],
    ]);

    acreSimaedExtracao('instituicao', ['instituicao_id', 'instituicao_superior_id', 'tipo', 'nome', 'municipio'], [
        ['100', null, 'Escola', 'ESCOLA A', 'Rio Branco'],
    ]);

    acreSimaedExtracao('escola', ['escola_id', 'codigo_inep', 'nome', 'situacao_codigo', 'email', 'latitude', 'longitude', 'localizacao_diferenciada_codigo', 'educacao_indigena'], [
        ['100', '12000100', 'ESCOLA A', '1', null, null, null, null, '0'],
    ]);

    acreSimaedExtracao('periodo_letivo', ['periodo_id', 'nome', 'ano_letivo', 'data_inicio', 'data_termino', 'dias_letivos', 'encerrado'], [
        ['5464', 'PERÍODO LETIVO - 2025', '2025', '2025-02-10', '2025-12-23', '200', '0'],
        ['9000', 'PERÍODO LETIVO - 2024', '2024', '2024-02-05', '2024-12-20', '200', '1'],
    ]);

    $semana = ['1', '1', '1', '1', '1', '0', '0'];
    acreSimaedExtracao('turma', ['turma_id', 'escola_id', 'periodo_id', 'ano_letivo', 'nome', 'turno_id', 'capacidade', 'tipo_atendimento_codigo', 'hora_inicio', 'hora_fim',
        'segunda', 'terca', 'quarta', 'quinta', 'sexta', 'sabado', 'domingo'], [
            ['1001', '100', '5464', '2025', '1º ANO A', '1', '35', '0', null, null, ...$semana],
            ['1002', '100', '5464', '2025', 'MULTI 1º E 2º', '1', '25', '0', null, null, ...$semana],
            ['1008', '100', '9000', '2024', '1º ANO A 2024', '1', '35', '0', null, null, ...$semana],
        ]);

    acreSimaedExtracao('turma_etapa', ['turma_id', 'etapa_id'], [
        ['1001', '205'], ['1002', '205'], ['1002', '206'], ['1008', '205'],
    ]);

    acreSimaedExtracao('programa_pedagogico', ['programa_id', 'etapa_id', 'vigencia_inicio'], [
        ['501', '205', '2025-02-10'],
        ['502', '206', '2025-02-10'],
        ['503', '205', '2024-02-05'],
        ['504', '300', '2025-02-10'],
    ]);

    acreSimaedExtracao('programa_componente', ['programa_id', 'componente_id', 'disciplina_id', 'nome', 'carga_horas', 'carga_minutos', 'aulas_semanais', 'duracao_aula_minutos'], [
        ['501', '1', '241', 'MATEMÁTICA', '200', '0', '5', '60'],
        ['501', '2', '261', 'PROJETO DE VIDA', '40', '0', '1', '60'],
        ['501', '3', '261', 'ELETIVA', '40', '0', '1', '60'],
        ['502', '4', '241', 'MATEMÁTICA', '160', '0', '4', '60'],
        ['503', '5', '241', 'Matemática', '180', '30', '5', '45'],
        ['503', '6', null, 'ATENDIMENTO EDUCACIONAL ESPECIALIZADO', null, null, null, null],
        ['504', '7', '244', 'LÍNGUA PORTUGUESA', '200', '0', '5', '60'],
    ]);

    acreSimaedExtracao('turma_componente', ['turma_componente_id', 'turma_id', 'periodo_id', 'programa_id', 'componente_id', 'disciplina_id', 'componente', 'fechado', 'encerrado'], [
        ['1', '1001', '5464', '501', '1', '241', 'MATEMÁTICA', '0', '0'],
        ['2', '1001', '5464', '501', '2', '261', 'PROJETO DE VIDA', '0', '0'],
        ['3', '1001', '5464', '501', '3', '261', 'ELETIVA', '0', '0'],
        // Multisseriada: matemática do 1º e do 2º ano, um componente na turma.
        ['4', '1002', '5464', '501', '1', '241', 'MATEMÁTICA', '0', '0'],
        ['5', '1002', '5464', '502', '4', '241', 'MATEMÁTICA', '0', '0'],
        ['6', '1008', '9000', '503', '5', '241', 'Matemática', '0', '1'],
        ['7', '1008', '9000', '503', '6', null, 'ATENDIMENTO EDUCACIONAL ESPECIALIZADO', '0', '1'],
        // Rejeitadas: etapa do programa fora da turma e turma não carregada.
        ['8', '1001', '5464', '504', '7', '244', 'LÍNGUA PORTUGUESA', '0', '0'],
        ['9', '9999', '5464', '501', '1', '241', 'MATEMÁTICA', '0', '0'],
    ]);
}

beforeEach(function () {
    $instituicao = LegacyInstitutionFactory::new()->current()->getKey();
    $usuario = LegacyUserFactory::new()->current()->getKey();

    config([
        'migracao-simaed.etapas' => [Turnos::class, EtapasDeEnsino::class, Disciplinas::class, Escolas::class, AnosLetivos::class, Turmas::class, ComponentesTurma::class],
        'migracao-simaed.instituicao_id' => $instituicao,
        'migracao-simaed.usuario_id' => $usuario,
    ]);

    DB::table('pmieducar.turma_turno')->insertOrIgnore([['id' => 1, 'nome' => 'Matutino', 'ativo' => 1]]);

    if (!DB::table('pmieducar.modulo')->where('ref_cod_instituicao', $instituicao)->where('nm_tipo', 'Bimestre')->exists()) {
        DB::table('pmieducar.modulo')->insert([
            'nm_tipo' => 'Bimestre', 'num_etapas' => 4, 'ref_cod_instituicao' => $instituicao,
            'ref_usuario_cad' => $usuario, 'data_cadastro' => now(), 'ativo' => 1,
        ]);
    }

    if (!DB::table('pmieducar.turma_tipo')->where('nm_tipo', 'Regular')->exists()) {
        DB::table('pmieducar.turma_tipo')->insert([
            'nm_tipo' => 'Regular', 'sgl_tipo' => 'REG', 'ref_cod_instituicao' => $instituicao,
            'ref_usuario_cad' => $usuario, 'data_cadastro' => now(), 'ativo' => 1,
        ]);
    }

    extracaoDeComponentesDaTurma();
});

it('grava os componentes das turmas, com as rejeições esperadas e conferência sem diferença', function () {
    $resultado = collect(app(ExecutorDeCarga::class)->executar())->keyBy('etapa')['componentes_turma'];

    expect([$resultado->status, $resultado->lidas, $resultado->gravadas, $resultado->rejeitadas])->toBe(['concluida', 9, 7, 2])
        ->and(DB::table('acre.carga_rejeicao')->where('entidade', 'turma_componente')->orderBy('id_simaed')->pluck('motivo', 'id_simaed')->all())
        ->toBe(['8' => 'A etapa do programa não é uma das etapas da turma.', '9' => 'Turma não carregada.']);

    foreach (app(Conferencia::class)->executar() as $linha) {
        expect($linha['diferenca'])->toBe(0, "Diferença na etapa {$linha['etapa']}");
    }
});

it('usa o componente da disciplina quando o nome é o mesmo e cria componentes próprios quando não é', function () {
    app(ExecutorDeCarga::class)->executar();
    $dePara = app(DeParaSimaed::class);

    $daTurma = fn (int $turma) => DB::table('modules.componente_curricular_turma as ct')
        ->join('modules.componente_curricular as c', 'c.id', '=', 'ct.componente_curricular_id')
        ->where('ct.turma_id', $dePara->buscar('turma', $turma))
        ->orderBy('c.nome')
        ->pluck('c.nome')
        ->all();

    expect($daTurma(1001))->toBe(['ELETIVA', 'MATEMÁTICA', 'PROJETO DE VIDA'])
        ->and($daTurma(1008))->toBe(['ATENDIMENTO EDUCACIONAL ESPECIALIZADO', 'MATEMÁTICA'])
        ->and($dePara->buscar('turma_componente', 6))->toBe($dePara->buscar('disciplina', 241))
        ->and(DB::table('modules.componente_curricular')->where('id', $dePara->buscar('componente', '261:PROJETO DE VIDA'))->value('area_conhecimento_id'))
        ->toBe(DB::table('modules.componente_curricular')->where('id', $dePara->buscar('disciplina', 261))->value('area_conhecimento_id'));
});

it('põe o componente uma vez na multisseriada, com a série de menor ordem', function () {
    app(ExecutorDeCarga::class)->executar();
    $dePara = app(DeParaSimaed::class);

    $linhas = DB::table('modules.componente_curricular_turma')->where('turma_id', $dePara->buscar('turma', 1002))->get();

    expect($linhas)->toHaveCount(1)
        ->and($linhas[0]->ano_escolar_id)->toBe($dePara->buscar('etapa', 205));
});

it('grava a matriz da série e da escola com a carga do ano mais recente e os anos somados', function () {
    app(ExecutorDeCarga::class)->executar();
    $dePara = app(DeParaSimaed::class);
    $matematica = $dePara->buscar('disciplina', 241);
    $primeiro = $dePara->buscar('etapa', 205);

    $serie = DB::table('modules.componente_curricular_ano_escolar')->where('componente_curricular_id', $matematica)->where('ano_escolar_id', $primeiro)->first();
    $escola = DB::table('pmieducar.escola_serie_disciplina')->where('ref_cod_disciplina', $matematica)->where('ref_ref_cod_serie', $primeiro)
        ->where('ref_ref_cod_escola', $dePara->buscar('escola', 100))->first();

    expect([(float) $serie->carga_horaria, (float) $serie->hora_falta, $serie->anos_letivos])->toBe([200.0, 1.0, '{2024,2025}'])
        ->and([(float) $escola->carga_horaria, $escola->aulas_por_semana, $escola->anos_letivos])->toBe([200.0, 5, '{2024,2025}']);
});

it('não duplica nada ao rodar de novo', function () {
    app(ExecutorDeCarga::class)->executar();
    $contar = fn () => [
        DB::table('modules.componente_curricular')->count(),
        DB::table('modules.componente_curricular_turma')->count(),
        DB::table('modules.componente_curricular_ano_escolar')->count(),
        DB::table('pmieducar.escola_serie_disciplina')->count(),
    ];
    $antes = $contar();

    app(ExecutorDeCarga::class)->executar();

    expect($contar())->toBe($antes);
});
