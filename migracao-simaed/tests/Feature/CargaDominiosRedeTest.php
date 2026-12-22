<?php

use Acre\MigracaoSimaed\Carga\DeParaSimaed;
use Acre\MigracaoSimaed\Carga\Etapas\Disciplinas;
use Acre\MigracaoSimaed\Carga\Etapas\Escolas;
use Acre\MigracaoSimaed\Carga\Etapas\EscolasEtapas;
use Acre\MigracaoSimaed\Carga\Etapas\EtapasDeEnsino;
use Acre\MigracaoSimaed\Carga\Etapas\MotivosEncerramento;
use Acre\MigracaoSimaed\Carga\Etapas\Regionais;
use Acre\MigracaoSimaed\Carga\ExecutorDeCarga;
use Acre\MigracaoSimaed\Conferencia\Conferencia;
use Database\Factories\LegacyInstitutionFactory;
use Database\Factories\LegacyUserFactory;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

require_once __DIR__ . '/../apoio.php';

uses(TestCase::class, DatabaseTransactions::class);

/**
 * Extração falsa com a forma das views reais (só as colunas que as etapas
 * leem), cobrindo os casos de cada etapa.
 */
function extracaoDeDominiosERede(): void
{
    acreSimaedExtracao('motivo_encerramento', ['motivo_id', 'motivo', 'situacao_censo_id', 'ativo'], [
        ['1', 'Abandonou o curso', '2', '1'],
        ['11', 'Aprovado', '5', '0'],
        ['99', 'Encerramento manual autorizado pela coordenação', null, '1'],
        ['101', 'Matricula cancelada (Indevida)', '0', '1'],
    ]);

    $colunasEtapa = ['etapa_id', 'nome', 'nivel_id', 'nivel', 'tipo_ensino_id', 'tipo_ensino', 'etapa_censo_codigo', 'ordem', 'ultima_etapa', 'idade_minima', 'idade_maxima'];
    acreSimaedExtracao('etapa', $colunasEtapa, [
        ['206', '2º Ano', '4', 'ENSINO FUNDAMENTAL', '1', 'ENSINO REGULAR', '15', '2', '1', null, null],
        ['205', '1º Ano', '4', 'ENSINO FUNDAMENTAL', '1', 'ENSINO REGULAR', '14', '1', '0', '6', '7'],
        ['286', '1ª ETAPA', '37', '3º SEGMENTO - EM - REGULAR', '2', 'EDUCACAO DE JOVENS E ADULTOS (EJA)', '71', '1', '1', null, null],
    ]);

    acreSimaedExtracao('disciplina', ['disciplina_id', 'nome', 'sigla', 'disciplina_censo_codigo'], [
        ['241', 'MATEMÁTICA', 'MAT', '3'],
        ['268', 'PROJETO DE VIDA', 'PROJ VIDA', '33'],
        ['261', 'OUTRAS', 'OUT', "99\t"],
    ]);

    acreSimaedExtracao('instituicao', ['instituicao_id', 'instituicao_superior_id', 'tipo', 'nome', 'municipio'], [
        ['1', null, 'Secretaria de Estado da Educação', 'SEE', 'Rio Branco'],
        ['25', '1', 'Secretaria Municipal de Educação', 'SECRETARIA MUNICIPAL DE ACRELANDIA-AC', 'Acrelândia'],
        ['46', '1', 'Secretaria Municipal de Educação', 'SECRETARIA MUNICIPAL DE XAPURI-AC', 'Xapuri'],
        ['900', null, 'Prefeitura do Município', 'PREFEITURA', 'Xapuri'],
        ['100', '25', 'Escola', 'ESCOLA ATIVA', 'Acrelândia'],
        ['101', '25', 'Escola', 'ESCOLA EXTINTA COM O MESMO INEP', 'Acrelândia'],
        ['102', '25', 'Escola', 'ESCOLA EXTINTA SEM MATRICULA', 'Acrelândia'],
        ['103', '46', 'Escola', 'ESCOLA SEM INEP', 'Xapuri'],
    ]);

    acreSimaedExtracao('escola', ['escola_id', 'codigo_inep', 'nome', 'situacao_codigo', 'email', 'latitude', 'longitude', 'localizacao_diferenciada_codigo', 'educacao_indigena'], [
        ['101', '12000001', 'ESCOLA EXTINTA COM O MESMO INEP', '3', null, null, null, null, '0'],
        ['100', '12000001', 'ESCOLA ATIVA', '1', 'escola@exemplo.ac.gov.br', '-9.9484809999999993', '-66.979776999999999', '2', '1'],
        ['102', '12000002', 'ESCOLA EXTINTA SEM MATRICULA', '3', null, null, null, '4', '0'],
        ['103', null, 'ESCOLA SEM INEP', '1', null, null, null, null, '0'],
    ]);

    acreSimaedExtracao('matricula', ['escola_id', 'etapa_id', 'ano_letivo'], [
        ['100', '205', '2025'],
        ['100', '205', '2024'],
        ['101', '205', '2023'],
        ['103', '206', '2025'],
    ]);

    acreSimaedExtracao('escola_etapa', ['escola_id', 'etapa_id', 'vagas'], [
        ['100', '205', null],
        ['100', '206', null],
        ['102', '205', null],
        ['103', '206', null],
        ['103', '999', null],
    ]);
}

beforeEach(function () {
    config([
        'migracao-simaed.etapas' => [
            MotivosEncerramento::class,
            EtapasDeEnsino::class,
            Disciplinas::class,
            Regionais::class,
            Escolas::class,
            EscolasEtapas::class,
        ],
        'migracao-simaed.instituicao_id' => LegacyInstitutionFactory::new()->current()->getKey(),
        'migracao-simaed.usuario_id' => LegacyUserFactory::new()->current()->getKey(),
    ]);

    extracaoDeDominiosERede();
});

it('carrega domínios e rede, com as rejeições esperadas e conferência sem diferença', function () {
    $resultados = collect(app(ExecutorDeCarga::class)->executar())->keyBy('etapa');

    expect($resultados->map(fn ($r) => [$r->status, $r->lidas, $r->gravadas, $r->rejeitadas])->all())->toBe([
        'motivos_encerramento' => ['concluida', 4, 3, 1],
        'etapas_ensino' => ['concluida', 3, 3, 0],
        'disciplinas' => ['concluida', 3, 3, 0],
        'regionais' => ['concluida', 2, 2, 0],
        'escolas' => ['concluida', 4, 3, 1],
        'escolas_etapas' => ['concluida', 5, 3, 2],
    ]);

    foreach (app(Conferencia::class)->executar() as $linha) {
        expect($linha['diferenca'])->toBe(0, "Diferença na etapa {$linha['etapa']}");
    }
});

it('liga os motivos às situações do i-Educar e cria os tipos de abandono', function () {
    app(ExecutorDeCarga::class)->executar(['motivos_encerramento']);
    $dePara = app(DeParaSimaed::class);

    expect($dePara->buscar('motivo_encerramento', 1))->toBe(MotivosEncerramento::ABANDONO)
        ->and($dePara->buscar('motivo_encerramento', 11))->toBe(1)
        ->and($dePara->buscar('motivo_encerramento', 101))->toBe(MotivosEncerramento::CANCELADA)
        ->and($dePara->buscar('motivo_encerramento', 99))->toBeNull()
        ->and(DB::table('pmieducar.abandono_tipo')->where('cod_abandono_tipo', $dePara->buscar('abandono_tipo', 1))->value('nome'))
        ->toBe('Abandonou o curso');
});

it('cria cursos por nível e séries na ordem do SIMAED', function () {
    app(ExecutorDeCarga::class)->executar(['etapas_ensino']);
    $dePara = app(DeParaSimaed::class);

    $fundamental = DB::table('pmieducar.curso')->where('cod_curso', $dePara->buscar('curso', 4))->first();
    $eja = DB::table('pmieducar.curso')->where('cod_curso', $dePara->buscar('curso', 37))->first();
    $primeiroAno = DB::table('pmieducar.serie')->where('cod_serie', $dePara->buscar('etapa', 205))->first();
    $segundoAno = DB::table('pmieducar.serie')->where('cod_serie', $dePara->buscar('etapa', 206))->first();

    expect($fundamental->nm_curso)->toBe('ENSINO FUNDAMENTAL')
        ->and($eja->nm_curso)->toBe('EDUCACAO DE JOVENS E ADULTOS (EJA) - 3º SEGMENTO - EM - REGULAR')
        ->and($fundamental->qtd_etapas)->toBe(2)
        ->and($fundamental->modalidade_curso)->toBe(1)
        ->and($eja->modalidade_curso)->toBe(3)
        ->and([$primeiroAno->etapa_curso, $primeiroAno->concluinte, (int) $primeiroAno->idade_inicial, $primeiroAno->etapa_educacenso])->toBe([1, 1, 6, 14])
        ->and([$segundoAno->etapa_curso, $segundoAno->concluinte, $segundoAno->ref_cod_curso])->toBe([2, 2, $fundamental->cod_curso]);
});

it('cria os componentes nas áreas da BNCC pelo código do Censo', function () {
    app(ExecutorDeCarga::class)->executar(['disciplinas']);
    $dePara = app(DeParaSimaed::class);

    $componente = fn (int $id) => DB::table('modules.componente_curricular as c')
        ->join('modules.area_conhecimento as a', 'a.id', '=', 'c.area_conhecimento_id')
        ->where('c.id', $dePara->buscar('disciplina', $id))
        ->first(['c.nome', 'c.tipo_base', 'c.codigo_educacenso', 'a.nome as area']);

    expect((array) $componente(241))->toBe(['nome' => 'MATEMÁTICA', 'tipo_base' => 1, 'codigo_educacenso' => 3, 'area' => 'Matemática'])
        ->and((array) $componente(268))->toMatchArray(['tipo_base' => 2, 'area' => 'Itinerários e parte diversificada'])
        ->and($componente(261)->codigo_educacenso)->toBe(99);
});

it('cria as escolas do recorte, com regional, e une os códigos com o mesmo INEP', function () {
    app(ExecutorDeCarga::class)->executar(['regionais', 'escolas']);
    $dePara = app(DeParaSimaed::class);

    $ativa = $dePara->buscar('escola', 100);
    $escola = DB::table('pmieducar.escola as e')
        ->join('cadastro.pessoa as p', 'p.idpes', '=', 'e.ref_idpes')
        ->join('public.regional_types as r', 'r.id', '=', 'e.regional_type_id')
        ->where('e.cod_escola', $ativa)
        ->first(['p.nome', 'e.sigla', 'e.situacao_funcionamento', 'e.dependencia_administrativa', 'e.localizacao_diferenciada', 'e.educacao_indigena', 'r.name as regional']);

    expect((array) $escola)->toBe([
        'nome' => 'ESCOLA ATIVA',
        'sigla' => '12000001',
        'situacao_funcionamento' => 1,
        'dependencia_administrativa' => 2,
        'localizacao_diferenciada' => 2,
        'educacao_indigena' => 1,
        'regional' => 'Acrelândia',
    ])
        ->and($dePara->buscar('escola', 101))->toBe($ativa)
        ->and($dePara->buscar('escola', 102))->toBeNull()
        ->and(DB::table('modules.educacenso_cod_escola')->where('cod_escola_inep', 12000001)->count())->toBe(1)
        ->and(DB::table('pmieducar.escola')->where('cod_escola', $dePara->buscar('escola', 103))->value('sigla'))->toBe('SIMAED103');
});

it('grava as ofertas por escola com os anos letivos das matrículas', function () {
    app(ExecutorDeCarga::class)->executar();
    $dePara = app(DeParaSimaed::class);

    $escola = $dePara->buscar('escola', 100);
    $serie = $dePara->buscar('etapa', 205);
    $curso = $dePara->buscar('curso', 4);

    expect(DB::table('pmieducar.escola_serie')->where(['ref_cod_escola' => $escola, 'ref_cod_serie' => $serie])->value('anos_letivos'))->toBe('{2024,2025}')
        ->and(DB::table('pmieducar.escola_serie')->where(['ref_cod_escola' => $escola, 'ref_cod_serie' => $dePara->buscar('etapa', 206)])->value('anos_letivos'))->toBe('{}')
        ->and(DB::table('pmieducar.escola_curso')->where(['ref_cod_escola' => $escola, 'ref_cod_curso' => $curso])->value('anos_letivos'))->toBe('{2024,2025}');
});

it('não duplica nada quando a carga roda de novo', function () {
    app(ExecutorDeCarga::class)->executar();

    $contar = fn () => [
        DB::table('pmieducar.escola')->count(),
        DB::table('cadastro.pessoa')->count(),
        DB::table('pmieducar.curso')->count(),
        DB::table('pmieducar.serie')->count(),
        DB::table('modules.componente_curricular')->count(),
        DB::table('modules.area_conhecimento')->count(),
        DB::table('public.regional_types')->count(),
        DB::table('pmieducar.abandono_tipo')->count(),
        DB::table('pmieducar.escola_serie')->count(),
    ];

    $antes = $contar();
    $resultados = app(ExecutorDeCarga::class)->executar();

    expect($contar())->toBe($antes)
        ->and(collect($resultados)->every(fn ($r) => $r->status === ExecutorDeCarga::CONCLUIDA))->toBeTrue();
});
