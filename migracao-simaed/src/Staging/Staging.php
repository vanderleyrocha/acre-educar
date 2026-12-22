<?php

namespace Acre\MigracaoSimaed\Staging;

use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use RuntimeException;

/**
 * Regras comuns da área intermediária (schema simaed).
 */
final class Staging
{
    public const string SCHEMA = 'simaed';

    /**
     * Nomes de view e de coluna vão para o SQL sem parâmetro: só aceita
     * identificadores simples, como os das views integracao.* do SIMAED.
     */
    public static function validarNome(string $nome): void
    {
        if (!preg_match('/^[a-z_][a-z0-9_]{0,62}$/', $nome)) {
            throw new InvalidArgumentException("Nome inválido para a área intermediária: {$nome}");
        }
    }

    public static function tabela(string $view): string
    {
        self::validarNome($view);

        return self::SCHEMA . ".\"{$view}\"";
    }

    public static function existe(string $view): bool
    {
        return DB::selectOne('SELECT to_regclass(?) IS NOT NULL AS existe', [self::tabela($view)])->existe;
    }

    /**
     * Garante que a view já foi carregada na área intermediária.
     */
    public static function exigir(string $view): void
    {
        if (!self::existe($view)) {
            throw new RuntimeException(sprintf(
                'A tabela %s não existe. Exporte a view com scripts/extrair-views.ps1 e rode: php artisan acre:simaed:staging %s',
                self::tabela($view),
                $view
            ));
        }
    }
}
