<?php

declare(strict_types=1);

namespace Nowo\ApiStudioBundle\Form;

use Nowo\ApiStudioBundle\ApiStudioBundle;
use Nowo\ApiStudioBundle\Assertion\AssertionDefinition;
use Nowo\ApiStudioBundle\Entity\ApiAssertion;
use Nowo\ApiStudioBundle\Enum\AssertionOperator;
use Nowo\ApiStudioBundle\Enum\AssertionType;
use Nowo\FormKitBundle\Attribute\FormKitConfig;
use Nowo\FormKitBundle\Form\FormOptionsTrait;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\EnumType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\OptionsResolver\OptionsResolver;

/**
 * An assertion of an endpoint (1.27.0, spec 004): type, target (header name, JSONPath, XPath), operator, expected
 * value (the JSON Schema for a schema assertion), on / off and order. The edit form carries the hidden row version
 * ({@see RowVersionField}). The rules between the fields are checked by
 * {@see AssertionDefinition} on submit.
 *
 * @extends AbstractType<ApiAssertion>
 */
#[FormKitConfig('api_studio')]
final class ApiAssertionFormType extends AbstractType
{
    use FormOptionsTrait;

    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        RowVersionField::add($builder, $options);
        $this->addWithDefaults($builder, 'type', EnumType::class, [
            'class'        => AssertionType::class,
            'choice_label' => static fn (AssertionType $type): string => 'assertion.type.' . $type->value,
        ]);
        $this->addText($builder, 'target', ['required' => false, 'help' => 'assertion.target_help', 'attr' => ['maxlength' => ApiAssertion::MAX_TARGET_LENGTH, 'class' => 'as-code-input']]);
        $this->addWithDefaults($builder, 'operator', EnumType::class, [
            'class'        => AssertionOperator::class,
            'choice_label' => static fn (AssertionOperator $operator): string => 'assertion.operator.' . $operator->value,
        ]);
        $this->addTextarea($builder, 'expected', ['required' => false, 'help' => 'assertion.expected_help', 'attr' => ['rows' => 4, 'class' => 'as-code-input']]);
        $this->addCheckbox($builder, 'enabled', ['required' => false]);
        $this->addInteger($builder, 'sortOrder', []);
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults([
            'data_class'         => ApiAssertion::class,
            'translation_domain' => ApiStudioBundle::TRANSLATION_DOMAIN,
        ]);
        RowVersionField::configure($resolver);
    }
}
