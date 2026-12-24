<?php

declare(strict_types=1);

/*
 * Style du code PHP : PER-CS, moins les règles qui défont les alignements et les méthodes sur une ligne du projet.
 * Vérifier : composer format:check — Corriger : composer format
 */

use PhpCsFixer\Config;
use PhpCsFixer\Finder;
use PhpCsFixer\Runner\Parallel\ParallelConfigFactory;

$finder = Finder::create()
    ->in([__DIR__ . '/config', __DIR__ . '/database', __DIR__ . '/examples', __DIR__ . '/public', __DIR__ . '/scripts', __DIR__ . '/src', __DIR__ . '/tests'])
    ->append([__FILE__])
    // Les vues mêlent HTML et PHP : le formateur les abîmerait.
    ->notPath('#^UI/View/#')
    ->notPath('#(^|/)vendor/#')
    // Réglages propres à une machine, hors Git.
    ->notName('*.local.php');

return (new Config())
    ->setParallelConfig(ParallelConfigFactory::detect())
    ->setCacheFile(__DIR__ . '/vendor/.php-cs-fixer.cache')
    ->setLineEnding("\n")
    ->setFinder($finder)
    ->setRules([
        '@PER-CS' => true,
        'blank_line_after_opening_tag' => false,
        'braces_position' => false,
        'method_argument_space' => ['on_multiline' => 'ignore', 'keep_multiple_spaces_after_comma' => true],
        'no_multiple_statements_per_line' => false,
        'single_space_around_construct' => false,
        'trailing_comma_in_multiline' => false,
    ]);
