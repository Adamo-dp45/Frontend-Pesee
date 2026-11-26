<?php

namespace App\Form\Champ;

use Symfony\Component\Form\Extension\Core\Type\FileType;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\Validator\Constraints\File;
use Symfony\Component\Validator\Constraints\Length;

/*
    - LE JUSTIFICATIF, POSÉ DANS LE FORMULAIRE QUI CRÉE LA LIGNE. On ne joint pas une pièce après
      coup : on la joint au moment où on a le papier en main — le reçu que le planteur vient de
      signer, le bordereau que la banque vient de tamponner. Un geste en deux temps se termine en
      un temps, et la pièce n'arrive jamais.

    - TROIS CHAMPS ET UN SEUL ENDROIT POUR LES DÉCRIRE. Cinq formulaires les portent ; recopiés
      cinq fois, leurs limites de taille et leurs listes de formats auraient divergé, et c'est
      l'API qui aurait tranché — après le téléversement, au moment le plus coûteux.

    - 'mapped: false' EST OBLIGATOIRE, et c'est le piège de ce fichier. Les contrôleurs envoient
      '$form->getData()' tel quel à l'API : un champ mappé partirait dans la charge utile de la
      ligne, qui ne le connaît pas. La pièce se dépose par un SECOND appel, sur une autre adresse.

    - LES MÊMES LIMITES QUE L'API, volontairement en double. Ici elles refusent le fichier AVANT
      que la ligne n'existe ; sans elles, on créerait le versement puis on échouerait à y joindre
      le document, et il n'y aurait plus d'écran pour réessayer. L'API reste la garde — elle
      revérifie tout — mais c'est le formulaire qui évite le demi-geste.
*/
final class Justificatif
{
    /* Ce que l'API accepte, à l'identique. Le PDF d'abord : un bordereau arrive numérisé. */
    public const FORMATS = ['application/pdf', 'image/jpeg', 'image/png', 'image/webp'];

    public const TAILLE_MAX = '5M';

    /*
        - LA MÊME BORNE, EN OCTETS. 'Assert\File' veut une chaîne, un contrôle à la main veut un
          nombre, et les deux doivent dire la même chose — d'où les deux constantes côte à côte
          plutôt qu'à deux endroits du projet. Les écrans React postent sans formulaire Symfony :
          c'est ce nombre que 'PieceJointeService' compare avant de téléverser.
    */
    public const TAILLE_MAX_OCTETS = 5 * 1024 * 1024;

    public static function ajouter(FormBuilderInterface $builder, string $aide): void
    {
        $builder
            ->add('justificatif', FileType::class, [
                'label' => 'Justificatif',
                'help' => $aide,
                'mapped' => false,
                'required' => false,
                /* 'accept' ne garde personne : il range seulement le sélecteur de fichiers du téléphone, où tout faire défiler est pénible. */
                'attr' => ['accept' => '.pdf,.jpg,.jpeg,.png,.webp'],
                'constraints' => [
                    new File(
                        maxSize: self::TAILLE_MAX,
                        mimeTypes: self::FORMATS,
                        maxSizeMessage: 'Le justificatif ne doit pas dépasser 5 Mo.',
                        mimeTypesMessage: 'Seuls les fichiers PDF, JPEG, PNG et WEBP sont acceptés.'
                    ),
                ],
            ])
            /*
                - LE NUMÉRO DE PIÈCE COMPTABLE, celui du classeur. À ne pas confondre avec la
                  référence d'un versement, qui vient de la passerelle et sert à la rapprocher.
            */
            ->add('justificatifReference', TextType::class, [
                'label' => 'Numéro de pièce',
                'help' => 'Facultatif — la référence sous laquelle ce document est classé.',
                'mapped' => false,
                'required' => false,
                'constraints' => [new Length(max: 60)],
            ])
            ->add('justificatifLibelle', TextType::class, [
                'label' => 'Intitulé du document',
                'help' => 'Facultatif — ce qu\'on lira dans la liste, à défaut du nom du fichier.',
                'mapped' => false,
                'required' => false,
                'constraints' => [new Length(max: 255)],
            ]);
    }
}
