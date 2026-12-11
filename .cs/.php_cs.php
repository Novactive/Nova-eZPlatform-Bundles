<?php

$component = $_ENV['COMPONENT'] ?? null;

$finder = PhpCsFixer\Finder::create();

if($component){
    $finder->in('components/'.$component);
}else{
    $finder->in('src');
}

return (new PhpCsFixer\Config())->setRules(
    [
        '@Symfony' => true,
        'array_syntax' => ['syntax' => 'short'],
        'increment_style' => ['style' => 'pre'],
        'ordered_imports' => true,
        'phpdoc_order' => true,
        'linebreak_after_opening_tag' => true,
        'phpdoc_no_package' => false,
        'phpdoc_inline_tag_normalizer' => false,
        'cast_spaces' => false,
        'single_line_throw' => false,
        'trailing_comma_in_multiline' => false,
        'global_namespace_import' => [
            'import_classes' => true,
            'import_constants' => false,
            'import_functions' => false,
        ],
        'array_indentation' => false,
        'blank_line_before_statement' => false,
        'no_empty_phpdoc' => false,
        'no_extra_blank_lines' => false,
        'no_null_property_initialization' => false,
        'no_unneeded_control_parentheses' => false,
        'no_useless_return' => false,
        'nullable_type_declaration_for_default_null_value' => false,
        'ordered_types' => false,
        'phpdoc_align' => false,
        'phpdoc_trim' => false,
        'phpdoc_trim_consecutive_blank_line_separation' => false,
        'simple_to_complex_string_variable' => false,
        'spaces_inside_parentheses' => false,
        'statement_indentation' => false,
        'trim_array_spaces' => false,
        'phpdoc_separation' => false,
        'no_superfluous_phpdoc_tags' => false,
        'fully_qualified_strict_types' => false,
        'operator_linebreak' => [
            'only_booleans' => true,
            'position' => 'end',
        ]
    ]
)->setFinder($finder);
