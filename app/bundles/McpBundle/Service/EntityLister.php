<?php

declare(strict_types=1);

namespace Mautic\McpBundle\Service;

use Mautic\CoreBundle\Helper\CoreParametersHelper;

/**
 * Lists the entities of a model the user may see.
 */
class EntityLister
{
    public function __construct(
        private readonly McpUserContext $auth,
        private readonly CoreParametersHelper $parameters,
    ) {
    }

    /**
     * @param string $alias Alias of the entity in the list query of its repository
     *
     * @return array{list<object>, int} the items of the page and the total number
     */
    public function list(object $model, string $permissionBase, string $alias, string $search, int $limit, int $offset, string $orderBy = '', string $orderDir = 'ASC'): array
    {
        $force = [];
        if (!$this->auth->canViewOther($permissionBase)) {
            // Contacts belong to their owner, everything else to its creator.
            $force[] = ['column' => $alias.('lead:leads' === $permissionBase ? '.owner_id' : '.createdBy'), 'expr' => 'eq', 'value' => $this->auth->currentUserId()];
        }
        $max    = (int) $this->parameters->get('mcp_page_limit', 50);
        $result = $model->getEntities([
            'start'          => max(0, $offset),
            'limit'          => min(max(1, $limit), $max),
            'filter'         => ['string' => $search, 'force' => $force],
            'orderBy'        => $orderBy,
            'orderByDir'     => $orderDir,
            'withTotalCount' => true,
            'ignore_paginator' => false,
        ]);

        if (is_array($result) && array_key_exists('results', $result)) {
            $items = is_array($result['results']) ? array_values($result['results']) : iterator_to_array($result['results'], false);

            return [$items, (int) ($result['count'] ?? count($items))];
        }
        $items = is_iterable($result) ? iterator_to_array($result, false) : [];

        return [$items, $result instanceof \Countable ? count($result) : count($items)];
    }
}
