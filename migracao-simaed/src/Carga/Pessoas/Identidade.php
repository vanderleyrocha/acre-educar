<?php

namespace Acre\MigracaoSimaed\Carga\Pessoas;

use Illuminate\Support\Str;

/**
 * Normalização e validação de dados de identificação.
 */
final class Identidade
{
    /**
     * Nome para comparação: sem acentos, em maiúsculas, com espaços simples.
     */
    public static function nome(?string $nome): ?string
    {
        if ($nome === null) {
            return null;
        }

        $nome = preg_replace('/\s+/', ' ', trim(mb_strtoupper(Str::ascii($nome))));

        return $nome === '' ? null : $nome;
    }

    /**
     * CPF só com dígitos, ou nulo se o número não for válido (11 dígitos,
     * dígitos verificadores corretos e não repetidos).
     */
    public static function cpf(?string $cpf): ?string
    {
        $cpf = preg_replace('/\D/', '', (string) $cpf);

        if (strlen($cpf) !== 11 || preg_match('/^(\d)\1{10}$/', $cpf)) {
            return null;
        }

        for ($posicao = 9; $posicao < 11; $posicao++) {
            $soma = 0;

            for ($i = 0; $i < $posicao; $i++) {
                $soma += (int) $cpf[$i] * (($posicao + 1) - $i);
            }

            $digito = ((10 * $soma) % 11) % 10;

            if ((int) $cpf[$posicao] !== $digito) {
                return null;
            }
        }

        return $cpf;
    }
}
