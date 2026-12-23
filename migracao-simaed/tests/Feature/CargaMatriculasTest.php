<?php

use Acre\MigracaoSimaed\Carga\DeParaSimaed;
use Acre\MigracaoSimaed\Carga\Etapas\Alunos;
use Acre\MigracaoSimaed\Carga\Etapas\Enturmacoes;
use Acre\MigracaoSimaed\Carga\Etapas\Escolas;
use Acre\MigracaoSimaed\Carga\Etapas\EtapasDeEnsino;
use Acre\MigracaoSimaed\Carga\Etapas\Matriculas;
use Acre\MigracaoSimaed\Carga\Etapas\MotivosEncerramento;
use Acre\MigracaoSimaed\Carga\Etapas\Turmas;
use Acre\MigracaoSimaed\Carga\Etapas\Turnos;
use Acre\MigracaoSimaed\Carga\ExecutorDeCarga;
use Acre\MigracaoSimaed\Conecta\ConferenciaConecta;
use Acre\MigracaoSimaed\Conecta\RelatorioConferencia;
use Acre\MigracaoSimaed\Conferencia\Conferencia;
use Database\Factories\LegacyInstitutionFactory;
use Database\Factories\LegacyUserFactory;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

require_once __DIR__ . '/../apoio.php';

uses(TestCase::class, DatabaseTransactions::class);

function extracaoDeMatriculas(): void
{
    acreSimaedExtracao('turno', ['turno_id', 'nome'], [['1', 'MANHÃ']]);

    acreSimaedExtracao('motivo_encerramento', ['motivo_id', 'motivo', 'situacao_censo_id', 'ativo'], [
        ['1', 'Abandonou o curso', '2', '1'],
        ['2', 'Foi transferido', '1', '1'],
        ['11', 'Aprovado', '5', '0'],
        ['99', 'Encerramento manual autorizado pela coordenação', null, '1'],
        ['101', 'Matricula cancelada (Indevida)', '0', '1'],
    ]);

    acreSimaedExtracao('etapa', ['etapa_id', 'nome', 'nivel_id', 'nivel', 'tipo_ensino_id', 'tipo_ensino', 'etapa_censo_codigo', 'ordem', 'ultima_etapa', 'idade_minima', 'idade_maxima'], [
        ['205', '1º Ano', '4', 'ENSINO FUNDAMENTAL', '1', 'ENSINO REGULAR', '14', '1', '0', null, null],
        ['300', 'EDUCACAO ESPECIAL', '30', 'EDUCACAO ESPECIAL', '3', 'EDUCACAO ESPECIAL', null, '1', '1', null, null],
    ]);

    acreSimaedExtracao('instituicao', ['instituicao_id', 'instituicao_superior_id', 'tipo', 'nome', 'municipio'], [['100', null, 'Escola', 'ESCOLA A', 'Rio Branco']]);
    acreSimaedExtracao('escola', ['escola_id', 'codigo_inep', 'nome', 'situacao_codigo', 'email', 'latitude', 'longitude', 'localizacao_diferenciada_codigo', 'educacao_indigena'], [
        ['100', '12000100', 'ESCOLA A', '1', null, null, null, null, '0'],
    ]);

    acreSimaedExtracao('periodo_letivo', ['periodo_id', 'nome', 'ano_letivo', 'data_inicio', 'data_termino', 'dias_letivos', 'encerrado'], [
        ['5464', 'PERÍODO LETIVO - 2025', '2025', '2025-02-10', '2025-12-23', '200', '0'],
    ]);

    $semana = ['1', '1', '1', '1', '1', '0', '0'];
    acreSimaedExtracao('turma', ['turma_id', 'escola_id', 'periodo_id', 'ano_letivo', 'nome', 'turno_id', 'capacidade', 'tipo_atendimento_codigo', 'hora_inicio', 'hora_fim',
        'segunda', 'terca', 'quarta', 'quinta', 'sexta', 'sabado', 'domingo'], [
            ['1001', '100', '5464', '2025', '1º ANO A', '1', '35', '0', null, null, ...$semana],
            ['1002', '100', '5464', '2025', '1º ANO B', '1', '35', '0', null, null, ...$semana],
            ['1003', '100', '5464', '2025', 'AEE', '1', '10', '5', null, null, ...$semana],
        ]);
    acreSimaedExtracao('turma_etapa', ['turma_id', 'etapa_id'], [['1001', '205'], ['1002', '205'], ['1003', '300']]);

    $colunasAluno = ['aluno_id', 'codigo_inep', 'nome', 'nome_social', 'data_nascimento', 'sexo', 'cor_codigo', 'povo_indigena',
        'nacionalidade_codigo', 'municipio_nascimento_ibge', 'cpf', 'nis', 'cartao_sus', 'rg', 'zona_residencial'];
    acreSimaedExtracao('aluno', $colunasAluno, array_map(
        fn ($id) => [(string) $id, null, "Aluno {$id}", null, '2015-01-01', 'F', '0', null, '1', null, null, null, null, null, null],
        range(501, 506)
    ));
    acreSimaedExtracao('aluno_responsavel', ['aluno_id', 'papel', 'nome', 'cpf'], [['501', 'FILIACAO 1', 'Mãe 501', null]]);

    $colunasMatricula = ['matricula_id', 'aluno_id', 'escola_id', 'etapa_id', 'ano_letivo', 'data_matricula', 'encerrada', 'data_encerramento', 'motivo_id', 'veio_transferido', 'situacao'];
    acreSimaedExtracao('matricula', $colunasMatricula, [
        ['9001', '501', '100', '205', '2025', '2025-02-10', '0', null, null, '0', 'Texto do SIMAED'],
        ['9002', '502', '100', '205', '2025', '2025-02-10', '1', '2025-05-10', '2', '0', 'Texto do SIMAED'],
        ['9003', '503', '100', '205', '2025', '2025-02-10', '1', '2025-06-01', '1', '0', 'Texto do SIMAED'],
        ['9004', '504', '100', '205', '2025', '2025-02-10', '1', '2025-12-20', '11', '1', 'Texto do SIMAED'],
        ['9005', '505', '100', '205', '2025', '2025-02-10', '1', '2025-02-20', '101', '0', 'Texto do SIMAED'],
        ['9006', '506', '100', '205', '2025', '2025-02-10', '1', '2025-04-01', '99', '0', 'Texto do SIMAED'],
        ['9007', '501', '100', '205', '2025', '2025-03-15', '0', null, null, '0', 'Texto do SIMAED'],
        ['9008', '501', '100', '300', '2025', '2025-04-01', '0', null, null, '0', 'Texto do SIMAED'],
        ['9009', '999', '100', '205', '2025', '2025-02-10', '0', null, null, '0', 'Texto do SIMAED'],
        // A mais recente do aluno 504, mas rejeitada (motivo 99): a última passa a ser a 9004.
        ['9010', '504', '100', '205', '2025', '2025-08-01', '1', '2025-09-01', '99', '0', 'Texto do SIMAED'],
    ]);

    acreSimaedExtracao('enturmacao', ['enturmacao_id', 'matricula_id', 'turma_id', 'ordem', 'data_enturmacao', 'remanejado', 'data_remanejamento', 'encerrada'], [
        ['70001', '9001', '1001', '3', '2025-02-10', '1', '2025-03-01', '1'],
        ['70002', '9001', '1002', '5', '2025-03-01', '0', null, '0'],
        ['70003', '9002', '1001', '7', '2025-02-10', '0', null, '1'],
        ['70004', '9003', '1001', '8', '2025-02-10', '0', null, '1'],
        ['70005', '9004', '1001', '9', '2025-02-10', '0', null, '1'],
        ['70006', '9005', '1001', '10', '2025-02-10', '0', null, '1'],
        ['70007', '9006', '1001', '11', '2025-02-10', '0', null, '1'],
        ['70008', '9008', '7777', '1', '2025-04-01', '0', null, '0'],
    ]);
}

beforeEach(function () {
    $instituicao = LegacyInstitutionFactory::new()->current()->getKey();
    $usuario = LegacyUserFactory::new()->current()->getKey();

    config([
        'migracao-simaed.etapas' => [
            Turnos::class, MotivosEncerramento::class, EtapasDeEnsino::class, Escolas::class,
            Alunos::class, Turmas::class, Matriculas::class, Enturmacoes::class,
        ],
        'migracao-simaed.instituicao_id' => $instituicao,
        'migracao-simaed.usuario_id' => $usuario,
    ]);

    DB::table('pmieducar.turma_turno')->insertOrIgnore([['id' => 1, 'nome' => 'Matutino', 'ativo' => 1]]);

    if (!DB::table('pmieducar.turma_tipo')->where('nm_tipo', 'Regular')->exists()) {
        DB::table('pmieducar.turma_tipo')->insert([
            'nm_tipo' => 'Regular', 'sgl_tipo' => 'REG', 'ref_cod_instituicao' => $instituicao,
            'ref_usuario_cad' => $usuario, 'data_cadastro' => now(), 'ativo' => 1,
        ]);
    }

    extracaoDeMatriculas();
});

it('carrega matrículas e enturmações, com as rejeições esperadas e conferência sem diferença', function () {
    $resultados = collect(app(ExecutorDeCarga::class)->executar())->keyBy('etapa');

    expect(collect(['matriculas', 'enturmacoes'])->map(fn ($e) => [$resultados[$e]->status, $resultados[$e]->lidas, $resultados[$e]->gravadas, $resultados[$e]->rejeitadas])->all())
        ->toBe([['concluida', 10, 7, 3], ['concluida', 8, 6, 2]]);

    foreach (app(Conferencia::class)->executar() as $linha) {
        expect($linha['diferenca'])->toBe(0, "Diferença na etapa {$linha['etapa']}");
    }
});

it('grava a situação da matrícula pelo motivo de encerramento', function () {
    app(ExecutorDeCarga::class)->executar();
    $dePara = app(DeParaSimaed::class);
    $matricula = fn (int $id) => DB::table('pmieducar.matricula')->where('cod_matricula', $dePara->buscar('matricula', $id))
        ->first(['aprovado', 'ativo', 'data_cancel', 'ref_cod_abandono_tipo', 'matricula_transferencia', 'ultima_matricula']);

    expect([$matricula(9001)->aprovado, $matricula(9001)->ativo, $matricula(9001)->data_cancel])->toBe([3, 1, null])
        ->and([$matricula(9002)->aprovado, substr($matricula(9002)->data_cancel, 0, 10)])->toBe([4, '2025-05-10'])
        ->and([$matricula(9003)->aprovado, $matricula(9003)->ref_cod_abandono_tipo])->toBe([6, $dePara->buscar('abandono_tipo', 1)])
        ->and([$matricula(9004)->aprovado, $matricula(9004)->data_cancel, $matricula(9004)->matricula_transferencia])->toBe([1, null, true])
        ->and([$matricula(9005)->aprovado, $matricula(9005)->ativo])->toBe([3, 0])
        ->and($dePara->buscar('matricula', 9006))->toBeNull()
        ->and($dePara->buscar('matricula', 9009))->toBeNull();

    // Aluno 501: a matrícula mais recente (9008, de 01/04) é a última.
    expect([$matricula(9001)->ultima_matricula, $matricula(9007)->ultima_matricula, $matricula(9008)->ultima_matricula])->toBe([0, 0, 1])
        ->and($matricula(9004)->ultima_matricula)->toBe(1);
});

it('avisa a matrícula regular ativa duplicada, mas não a do AEE', function () {
    $resultados = collect(app(ExecutorDeCarga::class)->executar())->keyBy('etapa');

    expect(DB::table('acre.carga_aviso')->where('carga_id', $resultados['matriculas']->cargaId)->orderBy('id_simaed')->pluck('tipo', 'id_simaed')->all())
        ->toBe(['9001' => 'matricula_ativa_duplicada', '9007' => 'matricula_ativa_duplicada']);
});

it('marca remanejamento e saída nas enturmações', function () {
    app(ExecutorDeCarga::class)->executar();
    $dePara = app(DeParaSimaed::class);
    $enturmacao = fn (int $id) => (array) DB::table('pmieducar.matricula_turma')->where('id', $dePara->buscar('enturmacao', $id))
        ->first(['sequencial', 'sequencial_fechamento', 'ativo', 'remanejado', 'transferido', 'abandono', 'data_exclusao']);

    expect($enturmacao(70001))->toBe(['sequencial' => 1, 'sequencial_fechamento' => 3, 'ativo' => 0, 'remanejado' => true, 'transferido' => false, 'abandono' => false, 'data_exclusao' => '2025-03-01 00:00:00'])
        ->and($enturmacao(70002))->toBe(['sequencial' => 2, 'sequencial_fechamento' => 5, 'ativo' => 1, 'remanejado' => false, 'transferido' => false, 'abandono' => false, 'data_exclusao' => null])
        ->and([$enturmacao(70003)['ativo'], $enturmacao(70003)['transferido'], $enturmacao(70003)['data_exclusao']])->toBe([0, true, '2025-05-10 00:00:00'])
        ->and([$enturmacao(70004)['ativo'], $enturmacao(70004)['abandono']])->toBe([0, true])
        ->and($enturmacao(70005)['ativo'])->toBe(1)
        ->and($enturmacao(70006)['ativo'])->toBe(0)
        ->and($dePara->buscar('enturmacao', 70007))->toBeNull()
        ->and($dePara->buscar('enturmacao', 70008))->toBeNull();
});

it('confere as matrículas carregadas contra o retrato do Conecta', function () {
    app(ExecutorDeCarga::class)->executar();

    $conecta = fn (int $id, ?int $ra, string $situacao, ?int $turma = 1001) => [
        'ano' => 2025, 'id_matricula_simaed' => $id, 'ra' => $ra, 'censo' => 12000100,
        'cod_turma' => $turma, 'situacao' => $situacao, 'data_matricula' => '2025-02-10',
    ];

    DB::table('conecta.matricula')->insert([
        $conecta(9002, 502, 'Transferido'),       // carregada, mesma turma
        $conecta(9004, 504, 'Aprovado'),          // carregada, mesma turma
        $conecta(9001, 501, 'Aprovado', 1001),    // carregada, mas a turma final no i-Educar é a 1002
        $conecta(9006, 506, 'Aprovado'),          // rejeitada na carga (motivo pendente)
        $conecta(9999, 777, 'Aprovado'),          // só no Conecta
    ]);
    DB::table('acre.retrato_conecta')->insert(['ano' => 2025, 'banco' => 'teste', 'linhas' => 5, 'extraido_em' => now()]);

    $r = app(ConferenciaConecta::class)->executar(2025);
    $classificacao = collect($r['classificacao'])->mapWithKeys(fn ($l) => ["{$l->origem}|{$l->carga}" => (int) $l->matriculas])->all();

    expect($classificacao)->toMatchArray([
        'nos dois|carregada' => 3,
        'nos dois|rejeitada' => 1,
        'só no Conecta|não carregada' => 1,
        'só no SIMAED|carregada' => 4,     // 9003, 9005, 9007, 9008
        'só no SIMAED|rejeitada' => 2,     // 9009 e 9010
    ])
        ->and([(int) $r['coerencia']->matriculas, (int) $r['coerencia']->escola_igual, (int) $r['coerencia']->aluno_igual, (int) $r['coerencia']->turma_igual])
        ->toBe([3, 3, 3, 2])
        ->and(RelatorioConferencia::markdown($r))->toContain('Das 5 matrículas do Conecta, 3 (60,00%) estão no i-Educar.');
});

it('não duplica nada quando a carga roda de novo', function () {
    app(ExecutorDeCarga::class)->executar();

    $contar = fn () => [DB::table('pmieducar.matricula')->count(), DB::table('pmieducar.matricula_turma')->count()];
    $antes = $contar();
    $resultados = app(ExecutorDeCarga::class)->executar();

    expect($contar())->toBe($antes)
        ->and(collect($resultados)->every(fn ($r) => $r->status === ExecutorDeCarga::CONCLUIDA))->toBeTrue();
});
