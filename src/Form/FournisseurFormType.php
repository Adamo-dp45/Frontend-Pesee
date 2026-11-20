<?php

namespace App\Form;

use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\ChoiceType;
use Symfony\Component\Form\Extension\Core\Type\IntegerType;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\OptionsResolver\OptionsResolver;
use Symfony\Component\Validator\Constraints\PositiveOrZero;
use Symfony\Component\Validator\Constraints\Length;
use Symfony\Component\Validator\Constraints\NotBlank;
use Symfony\Component\Validator\Constraints\NotNull;

/*
    - Le planteur. Ce que le web apporte et que le poste ne connaît pas : le numéro mobile money et
      son réseau. Sans eux la pesée s'enregistre, mais le versement est refusé.
*/
class FournisseurFormType extends AbstractType
{
    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $builder
            ->add('nom', TextType::class, [
                'label' => 'Nom',
                'constraints' => [
                    new NotBlank(),
                    new Length(max: 255),
                ],
            ])
            ->add('prenom', TextType::class, [
                'label' => 'Prénom',
                'required' => false,
                'constraints' => [new Length(max: 255)],
            ])
            ->add('codefournisseur', TextType::class, [
                'label' => 'Code',
                'help' => 'Le code du poste, s\'il en a un. Il sert à rapprocher les deux référentiels.',
                'required' => false,
                'constraints' => [new Length(max: 50)],
            ])
            ->add('contact1', TextType::class, [
                'label' => 'Numéro mobile money',
                'help' => 'C\'est sur ce numéro que part le versement. Dix chiffres, par exemple 07 01 02 03 04.',
                'required' => false,
                'constraints' => [new Length(max: 30)],
            ])
            ->add('contact2', TextType::class, [
                'label' => 'Autre numéro',
                'required' => false,
                'constraints' => [new Length(max: 30)],
            ])
            ->add('reseau', ChoiceType::class, [
                'label' => 'Réseau',
                'help' => 'Sans réseau, la passerelle ne sait pas où envoyer l\'argent.',
                'choices' => array_combine($options['reseaux'], $options['reseaux']),
                'placeholder' => '— Aucun —',
                'required' => false,
            ])
            /*
                - SON BARÈME DE TRANSPORT, à la place du prix au kilo qu'on saisissait ici. Un prix
                  sur une fiche ne se partageait pas : vingt planteurs du même village donnaient
                  vingt saisies à tenir d'accord à la main.
            */
            ->add('baremeTransport', ChoiceType::class, [
                'label' => 'Tarif transport',
                'help' => 'Pour les planteurs qui amènent eux-mêmes leur récolte : il leur est payé EN PLUS de ce qu\'elle vaut. Vide, ils suivent celui de leur catégorie — et à défaut, on ne leur paie pas de transport.',
                'choices' => array_flip($options['baremes']), // 'options()' rend 'id => libellé', ChoiceType attend l'inverse
                'placeholder' => '— Aucun tarif propre —',
                'required' => false,
            ])
            /*
                - LA DISTANCE DE SON TRAJET. Elle ne sert qu'aux barèmes par tranches, et elle leur
                  est indispensable : l'API refuse de rattacher un tel barème à un planteur qui n'en
                  a pas, sinon son transport resterait à zéro sans que rien ne le dise.
            */
            ->add('distanceKm', IntegerType::class, [
                'label' => 'Distance du trajet (km)',
                'help' => 'Obligatoire si son tarif se calcule par tranches de kilomètres.',
                'required' => false,
                'constraints' => [new PositiveOrZero()],
            ])
            /*
                - SA CLASSE, et donc son prix. Facultative : la quasi-totalité des planteurs reste au
                  prix du produit, et les forcer dans une catégorie « ordinaire » n'apporterait qu'une
                  ligne de plus à tenir.

                - MODIFIABLE À TOUT MOMENT, contrairement au pont bascule : reclasser quelqu'un est
                  une décision qu'on prend après l'avoir vu livrer, pas à son inscription. Les pesées
                  non encore payées suivent — l'API les revalorise.
            */
            ->add('categorie', ChoiceType::class, [
                'label' => 'Catégorie',
                'help' => 'Elle fixe son prix au kilo sur les produits que sa grille tarife. Sans catégorie, il est payé au prix du produit.',
                'choices' => array_flip($options['categories']), // 'options()' rend 'id => libellé', ChoiceType attend l'inverse
                'placeholder' => '— Aucune catégorie —',
                'required' => false,
            ])
        ;

        // Le pont bascule ne se choisit qu'à la création : déplacer un planteur détacherait ses pesées de leur référentiel local
        if($options['creation']) {
            $builder->add('site', ChoiceType::class, [
                'label' => 'Pont bascule',
                'choices' => array_flip($options['sites']), // 'options()' rend 'id => libellé', ChoiceType attend l'inverse
                'placeholder' => '— Choisir un pont bascule —',
                'constraints' => [new NotNull()],
            ]);
        }
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults([
            'csrf_protection' => true,
            'csrf_field_name' => '_token',
            'csrf_token_id' => 'fournisseur',
            'sites' => [],
            'reseaux' => [],
            'baremes' => [],
            'categories' => [],
            'creation' => false,
        ]);
    }
}
