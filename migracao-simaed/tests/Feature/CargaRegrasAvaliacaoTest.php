<?php

use Acre\MigracaoSimaed\Carga\DeParaSimaed;
use Acre\MigracaoSimaed\Carga\Etapas\EtapasDeEnsino;
use Acre\MigracaoSimaed\Carga\Etapas\RegrasAvaliacao;
use Acre\MigracaoSimaed\Carga\ExecutorDeCarga;
use Acre\MigracaoSimaed\Conferencia\Conferencia;
use Database\Factories\LegacyInstitutionFactory;
use Database\Factories\LegacyUserFactory;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

require_once __DIR__ . '/../apoio.php';

uses(TestCase::class, DatabaseTransactions::class);

function extracaoDeRegrasDeAvaliacao(): void
{
    acreSimaedExtracao('etapa', ['etapa_id', 'nome', 'nivel_id', 'nivel', 'tipo_ensino_id', 'tipo_ensino', 'etapa_censo_codigo', 'ordem', 'ultima_etapa', 'idade_minima', 'idade_maxima'], [
        ['205', '1º Ano', '4', 'ENSINO FUNDAMENTAL', '1', 'ENSINO REGULAR', '14', '1', '0', null, null],
        ['206', '2º Ano', '4', 'ENSINO FUNDAMENTAL', '1', 'ENSINO REGULAR', '15', '2', '0', null, null],
        ['286', '1ª ETAPA', '37', '3º SEGMENTO - EM - REGULAR', '2', 'EJA', '71', '1', '1', null, null],
        ['300', 'PRÉ-ESCOLAR I', '1', 'EDUCAÇÃO INFANTIL', '1', 'ENSINO REGULAR', '1', '1', '0', null, null],
    ]);

    acreSimaedExtracao('turma', ['turma_id', 'ano_letivo'], [
        ['1', '2025'], ['2', '2025'], ['3', '2025'], ['4', '2025'], ['5', '2024'],
    ]);

    acreSimaedExtracao('turma_etapa', ['turma_id', 'etapa_id'], [
        ['1', '205'], ['2', '206'], ['3', '286'], ['4', '300'], ['5', '206'],
    ]);

    acreSimaedExtracao('pacote_avaliacao', ['pacote_avaliacao_id', 'criterio_id', 'nome', 'instituicao_id', 'inativo', 'pacote_superior_id'], [
        ['10', '100', '2º Ano EF a 3ª série EM - Todas as áreas', '1', '0', null],
        ['11', '110', '1º Ano - Todas as Áreas', '1', '0', null],
        ['12', '120', 'Segmentos EJA', '1', '0', null],
        ['13', '100', 'Pacote de 2023', '1', '0', null],
        ['14', '999', 'Pacote sem divisões', '1', '0', null],
    ]);

    $colunasDivisao = ['divisao_id', 'criterio_id', 'nome', 'sigla', 'ordem', 'nota_maxima', 'recuperacao_parcial', 'recuperacao_final', 'divisao_avaliada_id', 'percentual_aprovacao'];

    acreSimaedExtracao('divisao_avaliacao', $colunasDivisao, [
        // Divisão de frequência: aponta para a divisão de nota e é ignorada.
        ['1000', '100', '1º BIMESTRE', '1B', '0', null, '0', '0', '1001', null],
        ['1001', '100', '1º BIMESTRE', '1B', '1', '10.000', '0', '0', null, null],
        ['1002', '100', '2º BIMESTRE', '2B', '2', '10.000', '0', '0', null, null],
        ['1003', '100', 'RECUPERAÇÃO 1º SEMESTRE', 'R1', '3', '10.000', '1', '0', null, '70'],
        ['1004', '100', '3º BIMESTRE', '3B', '4', '10.000', '0', '0', null, null],
        ['1005', '100', '4º BIMESTRE', '4B', '5', '10.000', '0', '0', null, null],
        // Alguns critérios gravam 7 em vez de 70.
        ['1006', '100', 'RECUPERAÇÃO 2º SEMESTRE', 'R2', '6', '10.000', '1', '0', null, '7'],
        ['1007', '100', 'RECUPERAÇÃO ANUAL', 'RA', '7', '10.000', '0', '1', null, '50'],
        ['1101', '110', '1º BIMESTRE', '1º BIM', '1', '.000', '0', '0', null, null],
        ['1102', '110', '2º BIMESTRE', '2º BIM', '2', '.000', '0', '0', null, null],
        ['1201', '120', 'NOTA 1', 'N1', '13', '10.000', '0', '0', null, null],
        ['1202', '120', 'RECUPERAÇÃO NOTA 1', 'REC 1', '14', '10.000', '1', '0', null, '70'],
        ['1203', '120', 'NOTA 2', 'N2', '15', '10.000', '0', '0', null, null],
        ['1204', '120', 'RECUPERAÇÃO NOTA 2', 'REC 2', '16', '10.000', '1', '0', null, '70'],
        ['1205', '120', 'RECUPERAÇÃO SEMESTRAL', 'REC SEM', '17', '10.000', '0', '1', null, '50'],
    ]);

    acreSimaedExtracao('programa_pedagogico', ['programa_id', 'etapa_id', 'vigencia_inicio'], [
        ['501', '206', '2025-02-10 00:00:00'],
        ['502', '205', '2025-02-10 00:00:00'],
        ['503', '286', '2025-02-10 00:00:00'],
        ['504', '206', '2024-02-19 00:00:00'],
        ['505', '206', '2023-03-06 00:00:00'],
        ['506', '205', '2025-02-10 00:00:00'],
    ]);

    acreSimaedExtracao('programa_componente', ['programa_id', 'componente_id', 'pacote_avaliacao_id'], [
        ['501', '1', '10'], ['501', '2', '10'], ['501', '3', '10'], ['501', '4', '11'],
        ['502', '1', '11'], ['502', '2', null],
        ['503', '1', '12'],
        ['504', '1', '10'],
        // 2023 não tem turmas: o pacote 13 fica fora da origem.
        ['505', '1', '13'],
        ['506', '1', '14'],
    ]);
}

beforeEach(function () {
    config([
        'migracao-simaed.etapas' => [EtapasDeEnsino::class, RegrasAvaliacao::class],
        'migracao-simaed.instituicao_id' => LegacyInstitutionFactory::new()->current()->getKey(),
        'migracao-simaed.usuario_id' => LegacyUserFactory::new()->current()->getKey(),
    ]);

    extracaoDeRegrasDeAvaliacao();
});

it('cria uma regra por pacote usado nos anos com turmas, com conferência sem diferença', function () {
    $resultado = collect(app(ExecutorDeCarga::class)->executar())->keyBy('etapa')['regras_avaliacao'];

    expect([$resultado->status, $resultado->lidas, $resultado->gravadas, $resultado->rejeitadas])->toBe(['concluida', 4, 3, 1]);

    foreach (app(Conferencia::class)->executar() as $linha) {
        expect($linha['diferenca'])->toBe(0, "Diferença na etapa {$linha['etapa']}");
    }
});

it('tira etapas, recuperações e médias das divisões do critério', function () {
    app(ExecutorDeCarga::class)->executar();
    $dePara = app(DeParaSimaed::class);

    $regular = DB::table('modules.regra_avaliacao')->where('id', $dePara->buscar('regra_avaliacao', 10))->first();
    $semNota = DB::table('modules.regra_avaliacao')->where('id', $dePara->buscar('regra_avaliacao', 11))->first();
    $recuperacoes = fn (string $pacote) => DB::table('modules.regra_avaliacao_recuperacao')
        ->where('regra_avaliacao_id', $dePara->buscar('regra_avaliacao', $pacote))
        ->orderBy('id')
        ->get(['descricao', 'etapas_recuperadas', 'substitui_menor_nota', 'media'])
        ->map(fn ($r) => [$r->descricao, $r->etapas_recuperadas, $r->substitui_menor_nota, (float) $r->media])
        ->all();

    expect([$regular->tipo_nota, $regular->tipo_progressao, (float) $regular->media, (float) $regular->media_recuperacao, (float) $regular->porcentagem_presenca, $regular->tipo_recuperacao_paralela, $regular->qtd_casas_decimais])
        ->toBe([1, 2, 7.0, 5.0, 75.0, 2, 1])
        ->and(DB::table('modules.formula_media')->where('id', $regular->formula_recuperacao_id)->value('formula_media'))->toBe('(Se / Et + Rc) / 2')
        ->and($recuperacoes('10'))->toBe([['R1', '1;2', true, 7.0], ['R2', '3;4', true, 7.0]])
        ->and($recuperacoes('12'))->toBe([['REC 1', '1', true, 7.0], ['REC 2', '2', true, 7.0]])
        ->and([$semNota->tipo_nota, $semNota->tipo_progressao, $semNota->media, $semNota->formula_recuperacao_id])->toBe([0, 1, null, null])
        ->and($recuperacoes('11'))->toBe([]);
});

it('liga cada série e ano ao pacote dominante e dá a regra sem nota à série sem pacote', function () {
    app(ExecutorDeCarga::class)->executar();
    $dePara = app(DeParaSimaed::class);

    $regra = fn (int $etapa, int $ano) => DB::table('modules.regra_avaliacao_serie_ano')
        ->where('serie_id', $dePara->buscar('etapa', $etapa))
        ->where('ano_letivo', $ano)
        ->value('regra_avaliacao_id');

    expect($regra(206, 2025))->toBe($dePara->buscar('regra_avaliacao', 10))
        ->and($regra(206, 2024))->toBe($dePara->buscar('regra_avaliacao', 10))
        ->and($regra(205, 2025))->toBe($dePara->buscar('regra_avaliacao', 11))
        ->and($regra(286, 2025))->toBe($dePara->buscar('regra_avaliacao', 12))
        ->and(DB::table('modules.regra_avaliacao')->where('id', $regra(300, 2025))->value('nome'))->toBe('SIMAED - sem nota')
        ->and(DB::table('acre.carga_aviso')->where('entidade', 'regra_serie_ano')->orderBy('id_simaed')->pluck('tipo', 'id_simaed')->all())
        ->toBe(['206:2025' => 'varios_pacotes', '300:2025' => 'sem_pacote']);
});

it('não duplica regras nem recuperações ao rodar de novo', function () {
    app(ExecutorDeCarga::class)->executar();
    $regras = DB::table('modules.regra_avaliacao')->count();
    $recuperacoes = DB::table('modules.regra_avaliacao_recuperacao')->count();

    app(ExecutorDeCarga::class)->executar();

    expect(DB::table('modules.regra_avaliacao')->count())->toBe($regras)
        ->and(DB::table('modules.regra_avaliacao_recuperacao')->count())->toBe($recuperacoes)
        ->and(DB::table('modules.regra_avaliacao_serie_ano')->count())->toBe(5);
});
