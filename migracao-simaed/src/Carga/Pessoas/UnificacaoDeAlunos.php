<?php

namespace Acre\MigracaoSimaed\Carga\Pessoas;

/**
 * Decide quais cadastros de aluno do SIMAED são a mesma pessoa.
 *
 * Regra conservadora: dois cadastros só se unem se tiverem o mesmo nome e a
 * mesma data de nascimento (normalizados) e, além disso, compartilharem o
 * código INEP, o CPF ou o nome da mãe. É a ordem de identidade do Conecta
 * (INEP, CPF, nome + nascimento + mãe), com a exigência de nome e nascimento
 * iguais em todos os casos.
 *
 * Antes de unir, o CPF e o INEP passam por uma verificação de conflito:
 * o mesmo valor em pessoas de nome ou nascimento diferentes indica erro de
 * digitação (por exemplo, o CPF da mãe no cadastro dos filhos). Nesses
 * casos, o valor é descartado de todos os cadastros do grupo e o conflito é
 * informado para revisão. O CPF igual ao de uma filiação do próprio aluno
 * também é descartado.
 */
final class UnificacaoDeAlunos
{
    /**
     * @var array<string, string> id => pai no union-find
     */
    private array $pai = [];

    /**
     * @var array<string, list<array{tipo: string, motivo: string, detalhe: array<string, mixed>}>> id => avisos
     */
    private array $avisos = [];

    /**
     * @var array<string, array{inep: string|null, cpf: string|null}> id => chaves aceitas
     */
    private array $chaves = [];

    /**
     * @param  iterable<array{id: string, nome: string|null, nascimento: string|null, inep: string|null, cpf: string|null, mae: string|null, cpfs_filiacao: list<string>}>  $alunos
     */
    public function __construct(iterable $alunos)
    {
        $porId = [];

        foreach ($alunos as $aluno) {
            $cpf = Identidade::cpf($aluno['cpf']);

            if ($cpf !== null && in_array($cpf, $aluno['cpfs_filiacao'], true)) {
                $this->avisar($aluno['id'], 'cpf_descartado', 'CPF igual ao de uma filiação do próprio aluno: não foi gravado.');
                $cpf = null;
            }

            $porId[$aluno['id']] = [
                'bloco' => Identidade::nome($aluno['nome']) . '|' . $aluno['nascimento'],
                'inep' => $aluno['inep'] !== null ? trim($aluno['inep']) : null,
                'cpf' => $cpf,
                'mae' => Identidade::nome($aluno['mae']),
            ];
            $this->pai[$aluno['id']] = $aluno['id'];
        }

        foreach (['inep', 'cpf'] as $chave) {
            $this->descartarConflitos($porId, $chave);
        }

        foreach ($porId as $id => $aluno) {
            $this->chaves[$id] = ['inep' => $aluno['inep'], 'cpf' => $aluno['cpf']];
        }

        $this->unir($porId);
    }

    /**
     * @return array<string, list<string>> id do principal => ids do grupo (principal primeiro)
     */
    public function grupos(): array
    {
        $grupos = [];

        // O PHP guarda chaves numéricas como inteiros: os códigos voltam a texto.
        foreach (array_keys($this->pai) as $id) {
            $id = (string) $id;
            $grupos[$this->raiz($id)][] = $id;
        }

        $resultado = [];

        foreach ($grupos as $ids) {
            usort($ids, fn ($a, $b) => $this->prioridade($b) <=> $this->prioridade($a));
            $resultado[$ids[0]] = $ids;
        }

        return $resultado;
    }

    /**
     * Chaves aceitas depois da verificação de conflitos.
     *
     * @return array{inep: string|null, cpf: string|null}
     */
    public function chaves(string $id): array
    {
        return $this->chaves[$id];
    }

    /**
     * @return array<string, list<array{tipo: string, motivo: string, detalhe: array<string, mixed>}>>
     */
    public function avisos(): array
    {
        return $this->avisos;
    }

    /**
     * @param  array<string, array{bloco: string, inep: string|null, cpf: string|null, mae: string|null}>  $porId
     */
    private function descartarConflitos(array &$porId, string $chave): void
    {
        $porValor = [];

        foreach ($porId as $id => $aluno) {
            if ($aluno[$chave] !== null) {
                $porValor[$aluno[$chave]][] = $id;
            }
        }

        foreach ($porValor as $ids) {
            $ids = array_map('strval', $ids);

            if (count($ids) < 2 || count(array_unique(array_map(fn ($id) => $porId[$id]['bloco'], $ids))) === 1) {
                continue;
            }

            foreach ($ids as $id) {
                $porId[$id][$chave] = null;
                $this->avisar($id, "{$chave}_conflito", strtoupper($chave) . ' compartilhado por pessoas de nome ou nascimento diferentes: não foi gravado.', [
                    'alunos' => array_values(array_diff($ids, [$id])),
                ]);
            }
        }
    }

    /**
     * @param  array<string, array{bloco: string, inep: string|null, cpf: string|null, mae: string|null}>  $porId
     */
    private function unir(array $porId): void
    {
        $primeiro = [];

        foreach ($porId as $id => $aluno) {
            $id = (string) $id;

            // Sem nome ou sem nascimento não há como comparar: não une.
            if (str_starts_with($aluno['bloco'], '|') || str_ends_with($aluno['bloco'], '|')) {
                continue;
            }

            foreach (['inep', 'cpf', 'mae'] as $chave) {
                if ($aluno[$chave] === null) {
                    continue;
                }

                $valor = "{$aluno['bloco']}|{$chave}|{$aluno[$chave]}";

                if (isset($primeiro[$valor])) {
                    $this->juntar($primeiro[$valor], $id);
                } else {
                    $primeiro[$valor] = $id;
                }
            }
        }
    }

    private function juntar(string $a, string $b): void
    {
        $raizA = $this->raiz($a);
        $raizB = $this->raiz($b);

        if ($raizA !== $raizB) {
            $this->pai[$raizB] = $raizA;
        }
    }

    private function raiz(string $id): string
    {
        while ((string) $this->pai[$id] !== $id) {
            $this->pai[$id] = $this->pai[$this->pai[$id]];
            $id = $this->pai[$id];
        }

        return $id;
    }

    /**
     * O principal do grupo é o cadastro com INEP, depois com CPF, depois o
     * mais recente (maior código do SIMAED).
     *
     * @return array{int, int, int}
     */
    private function prioridade(string $id): array
    {
        return [
            $this->chaves[$id]['inep'] !== null ? 1 : 0,
            $this->chaves[$id]['cpf'] !== null ? 1 : 0,
            (int) $id,
        ];
    }

    /**
     * @param  array<string, mixed>  $detalhe
     */
    private function avisar(string $id, string $tipo, string $motivo, array $detalhe = []): void
    {
        $this->avisos[$id][] = ['tipo' => $tipo, 'motivo' => $motivo, 'detalhe' => $detalhe];
    }
}
