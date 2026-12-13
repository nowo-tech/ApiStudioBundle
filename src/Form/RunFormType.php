<?php

declare(strict_types=1);

namespace Nowo\ApiStudioBundle\Form;

use Nowo\ApiStudioBundle\ApiStudioBundle;
use Nowo\ApiStudioBundle\Entity\ApiEnvironment;
use Nowo\ApiStudioBundle\Entity\ApiFolder;
use Nowo\FormKitBundle\Attribute\FormKitConfig;
use Nowo\FormKitBundle\Form\FormOptionsTrait;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\OptionsResolver\OptionsResolver;
use Symfony\Component\Validator\Constraints\Range;

/**
 * The options of a collection run (1.27.0, spec 004 FR-TEST-006): the folder (option `folders`, empty = the whole
 * service), the environment (option `environments`, of the service's workspace), the iterations (1 to option
 * `max_iterations`) and whether to stop at the first failure. Unmapped (array data).
 *
 * @extends AbstractType<array<string, mixed>>
 */
#[FormKitConfig('api_studio')]
final class RunFormType extends AbstractType
{
    use FormOptionsTrait;

    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        /** @var list<ApiFolder> $folders */
        $folders = $options['folders'];
        if ($folders !== []) {
            $this->addChoice($builder, 'folder', [
                'required'                  => false,
                'placeholder'               => 'run.whole_service',
                'choices'                   => $folders,
                'choice_value'              => static fn (?ApiFolder $folder): string => $folder?->getId() !== null ? (string) $folder->getId() : '',
                'choice_label'              => static fn (ApiFolder $folder): string => ApiFolderFormType::pathLabel($folder),
                'choice_translation_domain' => false,
            ]);
        }
        /** @var list<ApiEnvironment> $environments */
        $environments = $options['environments'];
        $this->addChoice($builder, 'environment', [
            'required'                  => false,
            'placeholder'               => 'run.no_environment',
            'choices'                   => $environments,
            'choice_value'              => static fn (?ApiEnvironment $environment): string => $environment?->getId() !== null ? (string) $environment->getId() : '',
            'choice_label'              => static fn (ApiEnvironment $environment): string => $environment->getName(),
            'choice_translation_domain' => false,
        ]);
        /** @var int $max */
        $max = $options['max_iterations'];
        $this->addInteger($builder, 'iterations', ['constraints' => [new Range(min: 1, max: $max)], 'attr' => ['min' => 1, 'max' => $max]]);
        $this->addCheckbox($builder, 'bail', ['required' => false, 'help' => 'run.bail_help']);
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults([
            'folders'            => [],
            'environments'       => [],
            'max_iterations'     => 10,
            'translation_domain' => ApiStudioBundle::TRANSLATION_DOMAIN,
            // 1.27.1 (audit ZIC-6): explicit, whatever the host's form defaults (the POST starts a run that sends).
            'csrf_protection' => true,
        ]);
        $resolver->setAllowedTypes('folders', 'array');
        $resolver->setAllowedTypes('environments', 'array');
        $resolver->setAllowedTypes('max_iterations', 'int');
    }
}
