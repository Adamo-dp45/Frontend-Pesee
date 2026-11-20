<?php

namespace App\Form;

use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\IntegerType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\OptionsResolver\OptionsResolver;
use Symfony\Component\Validator\Constraints\PositiveOrZero;

/*
    - UNE LIGNE DE LA SUITE : de tant à tant de kilomètres, tant de francs. Le kilomètre de fin est
      EXCLU, et celui de la dernière ligne se laisse vide — c'est elle qui prend tout ce qui dépasse.

    - Aucune règle de cohérence ici : une ligne ne voit pas ses voisines. C'est l'API qui vérifie la
      suite entière, et son message nomme les deux intervalles en cause.
*/
class TrancheFormType extends AbstractType
{
    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $builder
            ->add('kmMin', IntegerType::class, [
                'label' => 'À partir de (km)',
                'constraints' => [new PositiveOrZero()],
            ])
            ->add('kmMax', IntegerType::class, [
                'label' => 'Jusqu\'à (km, exclu)',
                'help' => 'Vide sur la dernière ligne : elle prend tout ce qui dépasse.',
                'required' => false,
                'constraints' => [new PositiveOrZero()],
            ])
            ->add('montant', IntegerType::class, [
                'label' => 'Montant (F CFA)',
                'constraints' => [new PositiveOrZero()],
            ])
        ;
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults(['csrf_protection' => false]); // Le jeton est porté par le formulaire parent
    }
}
