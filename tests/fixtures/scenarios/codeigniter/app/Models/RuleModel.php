<?php

namespace App\Models;

use CodeIgniter\Model;

/** Many rules, tried with validate(); no table is touched except by is_unique. */
class RuleModel extends Model
{
    protected $table = 'slugs';
    protected $allowedFields = ['slug', 'hits'];
    protected $validationRules = [
        'email' => 'required|valid_email',
        'age' => 'permit_empty|integer|greater_than[17]|less_than_equal_to[120]',
        'code' => 'if_exist|exact_length[3,5]|alpha_numeric',
        'kind' => 'in_list[a, b,c]',
        'nick' => 'min_length[2]|max_length[5]',
        'pass' => 'required',
        'again' => 'matches[pass]',
        'other' => 'differs[pass]',
        'ratio' => 'permit_empty|decimal',
        'n' => 'is_natural_no_zero|not_in_list[7,8]',
        'tag' => ['rules' => 'string|regex_match[/^[a-z-]+$/]', 'label' => 'Tag', 'errors' => ['string' => 'Tag is {field}: {value}']],
    ];
}
