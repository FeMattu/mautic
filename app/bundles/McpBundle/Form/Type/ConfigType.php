<?php

declare(strict_types=1);

namespace Mautic\McpBundle\Form\Type;

use Mautic\CoreBundle\Form\DataTransformer\ArrayLinebreakTransformer;
use Mautic\CoreBundle\Form\Type\YesNoButtonGroupType;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\NumberType;
use Symfony\Component\Form\Extension\Core\Type\TextareaType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\Validator\Constraints\Range;

/**
 * @extends AbstractType<array<mixed>>
 */
final class ConfigType extends AbstractType
{
    /**
     * @var list<string>
     */
    public const array PARAMETERS = ['mcp_oauth_registration', 'mcp_oauth_redirect_hosts', 'mcp_live_campaign_edits', 'mcp_oauth_access_ttl', 'mcp_rate_limit_requests'];

    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        foreach (['mcp_oauth_registration', 'mcp_live_campaign_edits'] as $name) {
            $builder->add($name, YesNoButtonGroupType::class, [
                'label' => 'mautic.mcp.config.'.$name,
                'data'  => (bool) ($options['data'][$name] ?? true),
                'attr'  => ['tooltip' => 'mautic.mcp.config.'.$name.'.tooltip'],
            ]);
        }

        $builder->add($builder->create('mcp_oauth_redirect_hosts', TextareaType::class, [
            'label'      => 'mautic.mcp.config.mcp_oauth_redirect_hosts',
            'label_attr' => ['class' => 'form-label'],
            'attr'       => ['class' => 'form-control', 'rows' => 5, 'tooltip' => 'mautic.mcp.config.mcp_oauth_redirect_hosts.tooltip'],
            'required'   => false,
        ])->addViewTransformer(new ArrayLinebreakTransformer()));

        foreach (['mcp_oauth_access_ttl' => [300, 86400], 'mcp_rate_limit_requests' => [10, 10000]] as $name => [$min, $max]) {
            $builder->add($name, NumberType::class, [
                'label'       => 'mautic.mcp.config.'.$name,
                'label_attr'  => ['class' => 'form-label'],
                'attr'        => ['class' => 'form-control', 'tooltip' => 'mautic.mcp.config.'.$name.'.tooltip'],
                'scale'       => 0,
                'constraints' => [new Range(min: $min, max: $max)],
            ]);
        }
    }

    public function getBlockPrefix(): string
    {
        return 'mcpconfig';
    }
}
