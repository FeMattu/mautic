<?php

declare(strict_types=1);

namespace Mautic\McpBundle\Security\Permissions;

use Mautic\CoreBundle\Security\Permissions\AbstractPermissions;
use Mautic\UserBundle\Form\Type\PermissionListType;
use Symfony\Component\Form\FormBuilderInterface;

final class McpPermissions extends AbstractPermissions
{
    public function __construct()
    {
        $this->permissions = [
            'access' => [
                'use'  => 1,
                'full' => 1024,
            ],
        ];
    }

    public function getName(): string
    {
        return 'mcp';
    }

    public function buildForm(FormBuilderInterface &$builder, array $options, array $data): void
    {
        $builder->add('mcp:access', PermissionListType::class, [
            'choices' => ['mautic.mcp.permissions.use' => 'use'],
            'label'   => 'mautic.mcp.permissions.access',
            'data'    => $data['access'] ?? [],
            'bundle'  => 'mcp',
            'level'   => 'access',
        ]);
    }
}
