<?php

namespace App\Form;

use App\Form\Champ\Justificatif;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\ChoiceType;
use Symfony\Component\Form\Extension\Core\Type\IntegerType;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\OptionsResolver\OptionsResolver;
use Symfony\Component\Validator\Constraints\Length;
use Symfony\Component\Validator\Constraints\NotNull;
use Symfony\Component\Validator\Constraints\PositiveOrZero;

/*
    - Le versement à un planteur, par mobile money. Rien n'est automatique : c'est un opérateur qui
      le déclenche, le planteur devant lui.

    - Le montant n'est pas borné ici au reste à payer : c'est l'API qui tranche, et elle seule
      connaît les versements EN VOL — ceux déjà sortis de la caisse mais pas encore confirmés. Une
      borne calculée à l'affichage laisserait engager deux fois la même somme.
*/
class PaiementFormType extends AbstractType
{
    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $builder
            /*
                - Le mode EN PREMIER : il décide de la caisse qui se vide et de tout ce qui suit.
                  Les espèces sont proposées en tête parce que c'est le geste le plus simple — rien
                  à joindre, rien à attendre — et parce que c'est le seul recours pour un planteur
                  sans téléphone.
                - L'attribut 'data-mode-reglement' est lu par 'modules/mode_reglement.js' : il
                  masque les deux champs mobiles quand on choisit les espèces. Le formulaire reste
                  valable sans JavaScript, les champs sont alors simplement visibles et ignorés par
                  l'API.
            */
            ->add('modeReglement', ChoiceType::class, [
                'label' => 'Mode de règlement',
                'choices' => array_flip($options['modes']),
                'placeholder' => false,
                'constraints' => [new NotNull(message: 'Le mode de règlement est obligatoire')],
                'attr' => ['data-mode-reglement' => 'mode'],
            ])
            /*
                - DEUX CHAMPS, UN PAR PART. Zéro veut dire « on ne verse rien sur celle-là », et c'est
                  un cas courant : la plupart des planteurs n'ont pas de transport, et régler la seule
                  récolte est le geste ordinaire du guichet.

                - ILS S'OUVRENT À ZÉRO, et non vides, contrairement à ceux de la modale de la file.
                  Un champ vide avec 'required' — que 'IntegerType' pose par défaut — fait lever au
                  NAVIGATEUR son « Veuillez renseigner ce champ » avant que le formulaire ne parte :
                  'empty_data' n'est jamais atteint. Le rendre facultatif pour contourner reviendrait
                  à éteindre une vérification pour une commodité d'affichage.

                - 'PositiveOrZero' et non 'Positive' sur chacun : exiger les deux strictement positifs
                  interdirait précisément ce que cet écran apporte. C'est l'API qui refuse les deux à
                  zéro, et qui borne chaque part — voir le commentaire de tête.
            */
            ->add('montantProduit', IntegerType::class, [
                'label' => 'Sur la récolte (F CFA)',
                'help' => 'Zéro pour ne rien verser sur la récolte. Elle se règle en plusieurs fois.',
                'constraints' => [
                    new NotNull(),
                    new PositiveOrZero(message: 'Le montant versé sur la récolte ne peut pas être négatif'),
                ],
            ])
            ->add('montantTransport', IntegerType::class, [
                'label' => 'Sur le transport (F CFA)',
                'help' => 'Zéro pour ne rien verser sur le transport. Il se règle en plusieurs fois, lui aussi.',
                'constraints' => [
                    new NotNull(),
                    new PositiveOrZero(message: 'Le montant versé sur le transport ne peut pas être négatif'),
                ],
            ])
            /*
                - Les deux champs qui suivent ne servent qu'au MOBILE MONEY. Ils ne sont donc plus
                  obligatoires au niveau du formulaire : exiger un numéro pour remettre des billets
                  à quelqu'un qui est devant soi n'aurait servi qu'à rendre le mode espèces
                  inutilisable.
                - C'est le CONTRÔLEUR qui les exige quand le mode choisi est mobile : la règle vit à
                  un seul endroit, et l'erreur se pose sous le champ concerné plutôt qu'en bandeau.
            */
            ->add('numeroDestinataire', TextType::class, [
                'label' => 'Numéro mobile money',
                'help' => 'Celui du planteur, pré-rempli. Vérifiez-le avec lui avant d\'engager.',
                'required' => false,
                'constraints' => [new Length(max: 30)],
            ])
            ->add('reseau', ChoiceType::class, [
                'label' => 'Réseau',
                'choices' => array_combine($options['reseaux'], $options['reseaux']),
                'placeholder' => '— Choisir un réseau —',
                'required' => false,
            ])
            /*
                - Celui-ci ne sert QU'AU CHÈQUE, et pour la même raison que les deux précédents ne
                  servent qu'au mobile : il reste facultatif ici, et c'est l'API qui l'exige quand
                  le mode l'impose. Sans lui, le versement est introuvable sur le relevé bancaire.
            */
            ->add('numeroCheque', TextType::class, [
                'label' => 'Numéro du chèque',
                'help' => 'Celui qui permettra de retrouver ce règlement sur le relevé bancaire.',
                'required' => false,
                'constraints' => [new Length(max: 50)],
            ])
        ;

        /*
            - LE REÇU SE JOINT MAINTENANT, pas plus tard : le planteur vient de signer, le papier
              est sur le comptoir. Repoussé à un second écran, il ne serait jamais numérisé.
        */
        Justificatif::ajouter($builder, 'Le reçu signé par le planteur, ou le talon du chèque. PDF ou photo, 5 Mo au plus.');
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults([
            'csrf_protection' => true,
            'csrf_field_name' => '_token',
            'csrf_token_id' => 'paiement',
            'reseaux' => [],
            'modes' => [],
        ]);
    }
}
