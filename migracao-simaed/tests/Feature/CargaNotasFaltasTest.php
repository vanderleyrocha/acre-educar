<?php

use Acre\MigracaoSimaed\Carga\DeParaSimaed;
use Acre\MigracaoSimaed\Carga\Etapas\Disciplinas;
use Acre\MigracaoSimaed\Carga\Etapas\Faltas;
use Acre\MigracaoSimaed\Carga\Etapas\Notas;
use Acre\MigracaoSimaed\Carga\Etapas\ResultadosComponente;
use Acre\MigracaoSimaed\Carga\ExecutorDeCarga;
use Acre\MigracaoSimaed\Conferencia\Conferencia;
use Database\Factories\LegacyInstitutionFactory;
use Database\Factories\LegacyUserFactory;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

require_once __DIR__ . '/../apoio.php';

uses(TestCase::class, DatabaseTransactions::class);

/** Matrículas do SIMAED "já carregadas" e seus códigos no i-Educar. */
const ACRE_TESTE_MATRICULAS = ['9001' => 800001, '9002' => 800002, '9004' => 800004];

/** Componente próprio "PROJETO DE VIDA", como a etapa de componentes o criaria. */
const ACRE_TESTE_PROJETO_DE_VIDA = 777001;

function extracaoDeNotasEFaltas(): void
{
    acreSimaedExtracao('disciplina', ['disciplina_id', 'nome', 'sigla', 'disciplina_censo_codigo'], [
        ['241', 'MATEMÁTICA', 'MAT', '3'],
        ['261', 'OUTRAS', 'OUT', '99'],
    ]);

    acreSimaedExtracao('conceito', ['conceito_id', 'nome', 'sigla'], [['1', 'MUITO BOM', 'MB']]);

    $colunasDivisao = ['divisao_id', 'criterio_id', 'nome', 'sigla', 'ordem', 'nota_maxima', 'recuperacao_parcial', 'recuperacao_final', 'divisao_avaliada_id', 'percentual_aprovacao'];
    acreSimaedExtracao('divisao_avaliacao', $colunasDivisao, [
        ['11', '100', '1º BIMESTRE', '1B', '1', '10', '0', '0', null, null],
        ['12', '100', '2º BIMESTRE', '2B', '2', '10', '0', '0', null, null],
        ['13', '100', 'RECUPERAÇÃO 1º SEMESTRE', 'R1', '3', '10', '1', '0', null, '70'],
        ['14', '100', '3º BIMESTRE', '3B', '4', '10', '0', '0', null, null],
        ['15', '100', '4º BIMESTRE', '4B', '5', '10', '0', '0', null, null],
        ['16', '100', 'RECUPERAÇÃO 2º SEMESTRE', 'R2', '6', '10', '1', '0', null, '70'],
        ['17', '100', 'RECUPERAÇÃO ANUAL', 'RA', '7', '10', '0', '1', null, '50'],
        ['18', '100', 'RECUPERAÇÃO ESPECIAL', 'RE', '8', '10', '0', '1', null, '50'],
        // Divisões de frequência dos bimestres.
        ['21', '100', '1º BIMESTRE', '1B', '0', null, '0', '0', '11', null],
        ['22', '100', '2º BIMESTRE', '2B', '0', null, '0', '0', '12', null],
        // Novo Ensino Médio: um só lançamento anual.
        ['31', '200', 'LANÇAMENTO ANUAL', 'LA', '10', '10', '0', '0', null, null],
    ]);

    acreSimaedExtracao('programa_componente', ['programa_id', 'componente_id', 'disciplina_id', 'nome'], [
        ['501', '1', '241', 'MATEMÁTICA'],
        ['501', '2', '261', 'PROJETO DE VIDA'],
        ['501', '3', '261', 'ITEM SEM COMPONENTE'],
        ['502', '4', '241', 'Matemática'],
        ['502', '5', '261', 'PROJETO DE VIDA'],
    ]);

    $colunasNota = ['nota_id', 'matricula_id', 'aluno_id', 'periodo_id', 'ano_letivo', 'programa_id', 'componente_id', 'divisao_id', 'nota', 'nota_processada', 'nota_conselho', 'conceito_id'];
    acreSimaedExtracao('nota', $colunasNota, [
        ['1', '9001', '501', '1', '2025', '501', '1', '11', '6.000', null, null, null],
        ['2', '9001', '501', '1', '2025', '501', '1', '12', '5.000', null, null, null],
        ['3', '9001', '501', '1', '2025', '501', '1', '13', '7.5000000000000004', null, null, null],
        ['4', '9001', '501', '1', '2025', '501', '1', '14', '8.000', null, null, null],
        ['5', '9001', '501', '1', '2025', '501', '1', '15', '9.000', null, null, null],
        ['6', '9001', '501', '1', '2025', '501', '1', '17', '6.000', null, null, null],
        ['7', '9001', '501', '1', '2025', '501', '2', '11', null, null, null, '1'],
        ['8', '9001', '501', '1', '2025', '501', '1', '18', '5.000', null, null, null],
        ['9', '9003', '503', '1', '2025', '501', '1', '11', '7.000', null, null, null],
        ['10', null, '504', '1', '2025', '501', '1', '11', '7.000', null, null, null],
        ['11', '9001', '501', '1', '2025', '501', '3', '11', '7.000', null, null, null],
        // Repetida: mesma matrícula, componente e etapa da nota 1, mais recente.
        ['12', '9001', '501', '1', '2025', '501', '1', '11', '4.000', null, null, null],
        ['13', '9002', '502', '1', '2025', '502', '4', '31', '8.500', null, null, null],
        // Lançamento final do 1º ano, sem divisão.
        ['14', '9001', '501', '1', '2025', '501', '2', '0', null, null, null, '1'],
    ]);

    acreSimaedExtracao('matricula', ['matricula_id', 'aluno_id', 'etapa_id', 'ano_letivo', 'encerrada'], [
        ['9001', '501', '205', '2025', '1'],
        ['9002', '502', '206', '2025', '1'],
        // Ainda em andamento: o resultado é parcial.
        ['9004', '505', '205', '2025', '0'],
    ]);

    acreSimaedExtracao('falta', ['falta_id', 'matricula_id', 'aluno_id', 'periodo_id', 'ano_letivo', 'programa_id', 'componente_id', 'divisao_id', 'faltas', 'faltas_abonadas'], [
        ['1', '9001', '501', '1', '2025', '501', '1', '21', '3', '1'],
        ['2', '9001', '501', '1', '2025', '501', '1', '22', '0', null],
        ['3', '9001', '501', '1', '2025', '501', '1', '17', '1', null],
        ['4', '9003', '503', '1', '2025', '501', '1', '21', '2', null],
    ]);

    acreSimaedExtracao('resultado_componente', ['matricula_id', 'aluno_id', 'periodo_id', 'ano_letivo', 'programa_id', 'componente_id', 'nota', 'nota_processada', 'nota_conselho',
        'nota_recuperacao_especial', 'conceito_id', 'faltas', 'percentual_frequencia', 'aprovado', 'aprovado_avaliacao', 'aprovado_frequencia'], [
            ['9001', '501', '1', '2025', '501', '1', '6.500', '6.4999999999999991', null, null, null, '2', '98', '1', '1', '1'],
            ['9001', '501', '1', '2025', '501', '2', null, null, null, null, '1', '0', '100', '1', '1', '1'],
            ['9002', '502', '1', '2025', '502', '4', '4.000', '4.000', null, null, null, '30', '60', '0', '0', '0'],
            ['9002', '502', '1', '2025', '502', '5', null, null, null, null, null, null, null, null, null, null],
            ['9003', '503', '1', '2025', '501', '1', '7.000', '7.000', null, null, null, '0', '100', '1', '1', '1'],
            ['9004', '505', '1', '2025', '501', '1', '3.000', '3.000', null, null, null, '0', '100', '0', '0', '1'],
            // Sem matrícula: o aluno 501 tem matrícula em outra etapa no ano.
            [null, '501', '1', '2025', '502', '4', null, null, null, null, null, null, null, '0', '0', '1'],
        ]);
}

beforeEach(function () {
    config([
        'migracao-simaed.etapas' => [Disciplinas::class, Notas::class, Faltas::class, ResultadosComponente::class],
        'migracao-simaed.instituicao_id' => LegacyInstitutionFactory::new()->current()->getKey(),
        'migracao-simaed.usuario_id' => LegacyUserFactory::new()->current()->getKey(),
    ]);

    extracaoDeNotasEFaltas();

    // Matrículas e componente próprio vêm de etapas anteriores.
    $cargaId = DB::table('acre.carga_simaed')->insertGetId(['etapa' => 'teste', 'status' => 'concluida', 'iniciada_em' => now()]);
    $dePara = app(DeParaSimaed::class);

    foreach (ACRE_TESTE_MATRICULAS as $simaed => $ieducar) {
        $dePara->registrar('matricula', $simaed, $ieducar, $cargaId);
    }

    $dePara->registrar('componente', '261:PROJETO DE VIDA', ACRE_TESTE_PROJETO_DE_VIDA, $cargaId);
});

function notaAluno(string $matricula): ?int
{
    $id = DB::table('modules.nota_aluno')->where('matricula_id', ACRE_TESTE_MATRICULAS[$matricula])->value('id');

    return $id === null ? null : (int) $id;
}

it('carrega notas, faltas e resultados, com as rejeições esperadas e conferência sem diferença', function () {
    $resultados = collect(app(ExecutorDeCarga::class)->executar())->keyBy('etapa');

    expect(collect(['notas', 'faltas', 'resultados_componente'])->map(fn ($e) => [$resultados[$e]->status, $resultados[$e]->lidas, $resultados[$e]->gravadas, $resultados[$e]->rejeitadas])->all())
        ->toBe([['concluida', 14, 8, 6], ['concluida', 4, 2, 2], ['concluida', 7, 3, 4]])
        ->and(DB::table('acre.carga_rejeicao')->where('entidade', 'nota')->orderByRaw('id_simaed::int')->pluck('motivo', 'id_simaed')->all())
        ->toBe([
            '1' => 'Nota repetida para a mesma matrícula, componente e etapa: ficou a mais recente.',
            '8' => 'Divisão sem equivalente no i-Educar (recuperação especial).',
            '9' => 'Matrícula não carregada.',
            '10' => 'Nota sem matrícula no SIMAED.',
            '11' => 'Componente não carregado.',
            '14' => 'Lançamento final sem divisão (1º ano): o conceito entra pelo resultado do componente.',
        ])
        ->and(DB::table('acre.carga_rejeicao')->where('entidade', 'resultado_componente')->where('id_simaed', 'like', 'aluno%')->value('motivo'))
        ->toBe('Resultado sem matrícula na etapa do programa: o aluno tem matrícula em outra etapa no ano.');

    foreach (app(Conferencia::class)->executar() as $linha) {
        expect($linha['diferenca'])->toBe(0, "Diferença na etapa {$linha['etapa']}");
    }
});

it('grava bimestres, recuperação específica na última etapa do semestre, recuperação final e conceito', function () {
    app(ExecutorDeCarga::class)->executar();
    $matematica = app(DeParaSimaed::class)->buscar('disciplina', 241);

    $notas = DB::table('modules.nota_componente_curricular')
        ->where('nota_aluno_id', notaAluno('9001'))
        ->orderBy('componente_curricular_id')->orderBy('etapa')
        ->get()
        ->map(fn ($n) => [(int) $n->componente_curricular_id, $n->etapa, $n->nota_arredondada, $n->nota_recuperacao_especifica])
        ->all();

    expect($notas)->toBe([
        [$matematica, '1', '4', null],
        [$matematica, '2', '5', '7.5'],
        [$matematica, '3', '8', null],
        [$matematica, '4', '9', null],
        [$matematica, 'Rc', '6', null],
        [ACRE_TESTE_PROJETO_DE_VIDA, '1', 'MB', null],
    ])
        ->and(DB::table('modules.nota_componente_curricular')->where('nota_aluno_id', notaAluno('9002'))->pluck('etapa')->all())->toBe(['4']);
});

it('grava as faltas menos as abonadas, na etapa da divisão de nota', function () {
    app(ExecutorDeCarga::class)->executar();

    $faltaAluno = DB::table('modules.falta_aluno')->where('matricula_id', ACRE_TESTE_MATRICULAS['9001'])->first();

    expect($faltaAluno->tipo_falta)->toBe(2)
        ->and(DB::table('modules.falta_componente_curricular')->where('falta_aluno_id', $faltaAluno->id)->orderBy('etapa')->pluck('quantidade', 'etapa')->all())
        ->toBe(['1' => 2, '2' => 0]);
});

it('grava a média e a situação do SIMAED, bloqueadas para recálculo', function () {
    app(ExecutorDeCarga::class)->executar();
    $matematica = app(DeParaSimaed::class)->buscar('disciplina', 241);

    $media = fn (string $matricula, int $componente) => DB::table('modules.nota_componente_curricular_media')
        ->where('nota_aluno_id', notaAluno($matricula))->where('componente_curricular_id', $componente)
        ->first(['media_arredondada', 'etapa', 'situacao', 'bloqueada']);

    expect((array) $media('9001', $matematica))->toBe(['media_arredondada' => '6.5', 'etapa' => 'Rc', 'situacao' => 1, 'bloqueada' => true])
        ->and((array) $media('9001', ACRE_TESTE_PROJETO_DE_VIDA))->toBe(['media_arredondada' => 'MB', 'etapa' => '1', 'situacao' => 1, 'bloqueada' => true])
        ->and((array) $media('9002', $matematica))->toBe(['media_arredondada' => '4', 'etapa' => '4', 'situacao' => 14, 'bloqueada' => true]);
});

it('rejeita o resultado parcial da matrícula em andamento e apaga a média parcial de uma carga anterior', function () {
    app(ExecutorDeCarga::class)->executar();
    $matematica = app(DeParaSimaed::class)->buscar('disciplina', 241);

    // Média parcial que uma carga anterior gravou para a matrícula em andamento.
    $notaAluno = DB::table('modules.nota_aluno')->where('matricula_id', ACRE_TESTE_MATRICULAS['9004'])->value('id')
        ?? DB::table('modules.nota_aluno')->insertGetId(['matricula_id' => ACRE_TESTE_MATRICULAS['9004']]);
    DB::table('modules.nota_componente_curricular_media')->insert([
        'nota_aluno_id' => $notaAluno, 'componente_curricular_id' => $matematica, 'media' => 3, 'media_arredondada' => '3',
        'etapa' => '4', 'situacao' => 2, 'bloqueada' => true,
    ]);

    app(ExecutorDeCarga::class)->executar();

    expect(DB::table('modules.nota_componente_curricular_media')->where('nota_aluno_id', $notaAluno)->count())->toBe(0)
        ->and(DB::table('acre.carga_rejeicao')->where('entidade', 'resultado_componente')->where('id_simaed', 'like', '9004:%')->value('motivo'))
        ->toBe('Resultado parcial: a matrícula ainda está em andamento no SIMAED.');
});

it('não duplica nada ao rodar de novo', function () {
    app(ExecutorDeCarga::class)->executar();
    $contar = fn () => array_map(fn ($t) => DB::table($t)->count(), [
        'modules.nota_aluno', 'modules.nota_componente_curricular', 'modules.falta_aluno',
        'modules.falta_componente_curricular', 'modules.nota_componente_curricular_media',
    ]);
    $antes = $contar();

    app(ExecutorDeCarga::class)->executar();

    expect($contar())->toBe($antes);

    foreach (app(Conferencia::class)->executar() as $linha) {
        expect($linha['diferenca'])->toBe(0, "Diferença na etapa {$linha['etapa']}");
    }
});
