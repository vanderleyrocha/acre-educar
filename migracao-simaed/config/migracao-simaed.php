<?php

use Acre\MigracaoSimaed\Carga\Etapas\Alunos;
use Acre\MigracaoSimaed\Carga\Etapas\AnosLetivos;
use Acre\MigracaoSimaed\Carga\Etapas\ComponentesTurma;
use Acre\MigracaoSimaed\Carga\Etapas\Disciplinas;
use Acre\MigracaoSimaed\Carga\Etapas\Enturmacoes;
use Acre\MigracaoSimaed\Carga\Etapas\Escolas;
use Acre\MigracaoSimaed\Carga\Etapas\EscolasEtapas;
use Acre\MigracaoSimaed\Carga\Etapas\EtapasDeEnsino;
use Acre\MigracaoSimaed\Carga\Etapas\Faltas;
use Acre\MigracaoSimaed\Carga\Etapas\Matriculas;
use Acre\MigracaoSimaed\Carga\Etapas\MotivosEncerramento;
use Acre\MigracaoSimaed\Carga\Etapas\Notas;
use Acre\MigracaoSimaed\Carga\Etapas\Regionais;
use Acre\MigracaoSimaed\Carga\Etapas\RegrasAvaliacao;
use Acre\MigracaoSimaed\Carga\Etapas\ResultadosComponente;
use Acre\MigracaoSimaed\Carga\Etapas\Turmas;
use Acre\MigracaoSimaed\Carga\Etapas\Turnos;

return [

    /*
     * Pasta com os arquivos exportados pelo scripts/extrair-views.ps1:
     * <view>.cols (colunas) e <view>.dat (dados do bcp).
     */
    'diretorio' => env('ACRE_SIMAED_DIRETORIO', storage_path('app/simaed')),

    /*
     * Linhas enviadas ao PostgreSQL por COPY de cada vez.
     */
    'tamanho_lote' => (int) env('ACRE_SIMAED_TAMANHO_LOTE', 5000),

    /*
     * Linhas por comando nas etapas que gravam em lote (alunos).
     */
    'tamanho_lote_gravacao' => 1000,

    /*
     * Limite de memória do PHP durante as etapas em lote. Com os 138 mil
     * alunos de 2025, a etapa de alunos passa de 512 MB.
     */
    'memoria' => env('ACRE_SIMAED_MEMORIA', '1G'),

    /*
     * Suspende os triggers de auditoria do núcleo nas tabelas que as etapas em
     * lote gravam (ver Acre\MigracaoSimaed\Carga\Auditoria). A origem de cada
     * registro continua no de-para, nas rejeições e nos avisos da carga.
     */
    'suspender_auditoria' => (bool) env('ACRE_SIMAED_SUSPENDER_AUDITORIA', true),

    /*
     * Instituição de destino (a SEE, em pmieducar.instituicao) e usuário
     * registrado como autor dos cadastros (pmieducar.usuario).
     */
    'instituicao_id' => (int) env('ACRE_SIMAED_INSTITUICAO_ID', 1),

    'usuario_id' => (int) env('ACRE_SIMAED_USUARIO_ID', 1),

    /*
     * Etapas de carga, na ordem em que rodam. A ordem segue o mapeamento do
     * plano: domínios (0), rede (1), calendário (2), currículo (3), pessoas
     * (4), turmas (5), matrículas (6), diário (7), resultados (8), histórico (9).
     */
    'etapas' => [
        // 0 Domínios
        Turnos::class,
        MotivosEncerramento::class,
        EtapasDeEnsino::class,
        Disciplinas::class,
        // 1 Rede
        Regionais::class,
        Escolas::class,
        EscolasEtapas::class,
        // 2 Calendário
        AnosLetivos::class,
        // 3 Currículo
        RegrasAvaliacao::class,
        // 4 Pessoas
        Alunos::class,
        // 5 Turmas
        Turmas::class,
        ComponentesTurma::class,
        // 6 Matrículas
        Matriculas::class,
        Enturmacoes::class,
        // 7 Diário
        Notas::class,
        Faltas::class,
        // 8 Resultados
        ResultadosComponente::class,
    ],

    /*
     * Calendário. O SIMAED não guarda as datas dos bimestres: o período
     * letivo é dividido em partes de duração igual (decisão S7 do plano).
     * Período com pelo menos dias_periodo_anual dias corridos é anual.
     * Os módulos são procurados pelo nome em pmieducar.modulo.
     */
    'dias_periodo_anual' => 250,

    'modulo_anual' => 'Bimestre',

    'etapas_periodo_anual' => 4,

    'modulo_semestral' => 'Semestre',

    'etapas_periodo_semestral' => 2,

    /*
     * Curso em que mais que esta proporção das turmas tem período próprio
     * (diferente do período principal da escola, como a EJA semestral) deixa
     * de seguir o ano letivo da escola: cada turma dele ganha módulos próprios.
     */
    'proporcao_turmas_proprias' => 0.5,

    /*
     * Turmas: tipo de turma (pmieducar.turma_tipo, pelo nome) e tipo de
     * boletim (1 = numérico) até as regras de avaliação serem carregadas.
     */
    'tipo_turma' => 'Regular',

    'tipo_boletim' => 1,

    /*
     * Regras de avaliação: média de aprovação quando o pacote do SIMAED não
     * tem recuperação parcial com percentual, e frequência mínima por
     * componente (75% em 2024, ver levantamento do SIMAED, 3.3).
     */
    'media_aprovacao' => 7,

    'porcentagem_presenca' => 75,

    /*
     * Etapa do i-Educar que recebe a nota de um critério com uma só divisão
     * normal (o lançamento anual do Novo Ensino Médio), já que as turmas têm
     * módulos de 4 bimestres.
     */
    'etapa_lancamento_unico' => 4,

    /*
     * Tipo de atendimento da turma no SIMAED => local de funcionamento
     * diferenciado no i-Educar (2 unidade socioeducativa, 3 unidade
     * prisional). HIPÓTESE: os códigos 2 e 3 do SIMAED seguem o layout antigo
     * do Censo. Os demais (0, 1, 4, 5) já são o tipo de atendimento do Censo.
     */
    'local_funcionamento_por_atendimento' => [
        2 => 2,
        3 => 3,
    ],

    /*
     * Turno do SIMAED (TB_TURNO.ID_TURNO) => pmieducar.turma_turno.id.
     * Os turnos intermediários do SIMAED (8 e 9) não têm equivalente no
     * i-Educar e ficam rejeitados até a SEE decidir o destino.
     */
    'turnos' => [
        1 => 1, // Manhã => Matutino
        3 => 2, // Tarde => Vespertino
        5 => 3, // Noite => Noturno
        7 => 4, // Integral => Integral
    ],

    /*
     * Motivo de encerramento do SIMAED (TB_MOTIVO_ENCERRAMENTO_MATRICULA) =>
     * situação da matrícula no i-Educar (App_Model_MatriculaSituacao):
     * 1 aprovado, 2 reprovado, 4 transferido, 5 reclassificado, 6 abandono,
     * 13 aprovado pelo conselho, 15 falecido. 0 = matrícula cancelada
     * (pmieducar.matricula.ativo = 0). Os motivos de abandono (6) também
     * viram um tipo de abandono (pmieducar.abandono_tipo).
     *
     * Ficam de fora, até decisão da SEE, os motivos sem equivalente claro:
     * -1, 4, 7, 13, 14, 19, 20, 21, 22, 98, 99, 103 e 104. Ver a seção 3.1 do
     * levantamento do SIMAED e a decisão S6 do plano.
     */
    'motivos' => [
        1 => 6,    // Abandonou o curso
        2 => 4,    // Foi transferido
        3 => 15,   // Falecimento
        5 => 5,    // Foi reclassificado
        6 => 6,    // Pais e/ou responsável desempregado
        8 => 6,    // Saiu por motivo de alvará de soltura
        9 => 6,    // Desistente (nunca frequentou a escola)
        10 => 6,   // Deixou de frequentar
        11 => 1,   // Aprovado
        12 => 2,   // Reprovado
        15 => 4,   // Remanejado de modalidade
        16 => 13,  // Aprovado pelo conselho de classe
        17 => 5,   // Reclassificação por aceleração
        18 => 5,   // Reclassificação por avanço
        100 => 5,  // Avanço escolar
        101 => 0,  // Matrícula cancelada (indevida)
        102 => 6,  // Desistente da alocação - chamada pública
    ],

    /*
     * Tipo de ensino do SIMAED => modalidade do curso no i-Educar
     * (ModalidadeCurso: 1 regular, 2 especial, 3 EJA, 4 profissional).
     * Os níveis profissionalizantes sobrescrevem a modalidade do tipo.
     */
    'modalidade_por_tipo_ensino' => [
        1 => 1, // Ensino regular
        2 => 3, // EJA
        3 => 2, // Educação especial
        4 => 1, // Atividade complementar
        5 => 1, // Programa Caminhos da Educação do Campo
        6 => 1, // Programa Aprender é o Caminho
    ],

    'modalidade_por_nivel' => [
        38 => 4, // EJA 3º segmento - EM profissionalizante
        39 => 4, // Ensino Médio - educação profissional
    ],

    /*
     * Área de conhecimento (BNCC) de cada disciplina, pelo código de
     * disciplina do Censo. O que não estiver aqui vai para a área padrão.
     */
    'areas' => [
        'Linguagens' => [6, 7, 8, 9, 10, 11, 23, 27],
        'Matemática' => [3],
        'Ciências da Natureza' => [1, 2, 4, 5],
        'Ciências Humanas' => [12, 13, 14, 28, 29],
        'Ensino Religioso' => [26],
    ],

    'area_padrao' => 'Itinerários e parte diversificada',

    /*
     * Tipo de base do componente (ComponenteCurricular_Model_TipoBase:
     * 1 comum, 2 diversificada, 3 profissional), pelo código do Censo.
     * O padrão é 1.
     */
    'tipo_base' => [
        16 => 2, // Informática
        17 => 3, // Áreas profissionalizantes
        33 => 2, // Projeto de vida
        99 => 2, // Outras áreas
    ],

    /*
     * Tipo de instituição do SIMAED tratado como regional (núcleo da SEE em
     * cada município). Vira public.regional_types.
     */
    'tipo_regional' => 'Secretaria Municipal de Educação',

    /*
     * Conferência com o Conecta: .env do Conecta, de onde a conexão MySQL é
     * lida na hora (nada é copiado para a configuração do i-Educar), e data da
     * cópia do SIMAED em uso, para separar o que o Conecta recebeu depois dela.
     */
    'env_conecta' => env('ACRE_CONECTA_ENV'),

    'data_copia_simaed' => env('ACRE_SIMAED_DATA_COPIA', '2025-12-01'),

];
