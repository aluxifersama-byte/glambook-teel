<?php

function e(?string $value): string
{
    return htmlspecialchars($value ?? '', ENT_QUOTES, 'UTF-8');
}

function app_url(string $path = ''): string
{
    $basePath = '/glambook';
    $cleanPath = ltrim($path, '/');

    return $cleanPath === '' ? $basePath . '/' : $basePath . '/' . $cleanPath;
}

function page_title(string $title): string
{
    return $title . ' | GlamBook';
}

function client_search_tokens(string $search): array
{
    $parts = preg_split('/\s+/', trim($search));

    return array_values(array_filter($parts ?: [], static function ($part) {
        return $part !== '';
    }));
}

function add_client_search_filter(array &$where, array &$params, string $search, string $clientAlias = 'cp', string $userAlias = 'u', string $prefix = 'client_search'): void
{
    $search = trim(preg_replace('/\s+/', ' ', $search));

    if ($search === '') {
        return;
    }

    $fullSearchFields = [
        "{$clientAlias}.fname",
        "{$clientAlias}.lname",
        "CONCAT({$clientAlias}.fname, ' ', {$clientAlias}.lname)",
        "CONCAT({$clientAlias}.lname, ' ', {$clientAlias}.fname)",
        "{$userAlias}.phone_number",
        "{$userAlias}.email",
    ];
    $conditions = [];

    foreach ($fullSearchFields as $index => $field) {
        $param = $prefix . '_full_' . $index;
        $params[$param] = '%' . $search . '%';
        $conditions[] = "{$field} LIKE :{$param}";
    }

    $tokens = client_search_tokens($search);
    if (count($tokens) > 1) {
        $tokenConditions = [];

        foreach ($tokens as $index => $token) {
            $fnameParam = $prefix . '_token_' . $index . '_fname';
            $lnameParam = $prefix . '_token_' . $index . '_lname';
            $phoneParam = $prefix . '_token_' . $index . '_phone';
            $emailParam = $prefix . '_token_' . $index . '_email';
            $params[$fnameParam] = '%' . $token . '%';
            $params[$lnameParam] = '%' . $token . '%';
            $params[$phoneParam] = '%' . $token . '%';
            $params[$emailParam] = '%' . $token . '%';
            $tokenConditions[] = "(
                {$clientAlias}.fname LIKE :{$fnameParam}
                OR {$clientAlias}.lname LIKE :{$lnameParam}
                OR {$userAlias}.phone_number LIKE :{$phoneParam}
                OR {$userAlias}.email LIKE :{$emailParam}
            )";
        }

        $conditions[] = '(' . implode(' AND ', $tokenConditions) . ')';

        $firstLastParam = $prefix . '_first_last';
        $lastFirstParam = $prefix . '_last_first';
        $params[$firstLastParam] = '%' . $tokens[0] . ' ' . $tokens[count($tokens) - 1] . '%';
        $params[$lastFirstParam] = '%' . $tokens[count($tokens) - 1] . ' ' . $tokens[0] . '%';
        $conditions[] = "CONCAT({$clientAlias}.fname, ' ', {$clientAlias}.lname) LIKE :{$firstLastParam}";
        $conditions[] = "CONCAT({$clientAlias}.lname, ' ', {$clientAlias}.fname) LIKE :{$lastFirstParam}";
    }

    $where[] = '(' . implode(' OR ', $conditions) . ')';
}
