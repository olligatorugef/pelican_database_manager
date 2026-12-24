<h1 align="center">Database Manager pour Pelican Panel</h1>

<p align="center"><b>Gérez les bases de données de vos serveurs directement dans le panel. Sans phpMyAdmin, sans Adminer, rien à installer.</b><br>
Parcourez et modifiez les lignes, changez tables, colonnes, index et clés étrangères, lancez du SQL, importez et exportez.</p>

<p align="center"><img src="https://raw.githubusercontent.com/olligatorugef/pelican_database_manager/master/docs/cover.fr.png" alt="Database Manager"></p>

<p align="center">
  <a href="https://github.com/olligatorugef/pelican_database_manager/blob/master/README.md">English</a> ·
  <a href="#installation">Installation</a> ·
  <a href="#fonctions">Fonctions</a> ·
  <a href="#sécurité">Sécurité</a> ·
  <a href="#pelican-mcp">MCP</a>
</p>

---

Chaque serveur a une page **Gestion des bases** à côté de *Bases de données*. Elle n'apparaît que si le serveur a au moins une base.

<p align="center"><img src="https://raw.githubusercontent.com/olligatorugef/pelican_database_manager/master/docs/screen-data.fr.png" alt="Navigateur de données et éditeur de lignes"></p>
<p align="center"><img src="https://raw.githubusercontent.com/olligatorugef/pelican_database_manager/master/docs/screen-sql.fr.png" alt="Console SQL et éditeur de structure"></p>

## Fonctions

**Tables**
- Liste des tables et vues avec lignes, taille, moteur, interclassement et dernière modification ; recherche et tri.
- Création d'une table avec ses colonnes (type, taille, défaut, NULL, AUTO_INCREMENT, clé primaire), moteur et interclassement.
- Renommer, dupliquer (avec ou sans les lignes), optimiser, vérifier, vider (TRUNCATE) et supprimer, une par une ou en lot.
- Affichage du `CREATE` de chaque table.

**Données**
- Navigateur paginé (25 à 250 lignes), tri sur chaque colonne, recherche dans toutes les colonnes, filtre `WHERE` libre.
- Insérer, modifier, dupliquer et supprimer des lignes, suppression en lot. Le formulaire suit les types : listes pour ENUM et SET, zones de texte pour TEXT et JSON, cases NULL, valeurs par défaut affichées.
- Les lignes sont retrouvées par leur clé primaire (ou un index unique) : une modification ne touche jamais une autre ligne.
- Valeurs binaires affichées en hexadécimal et laissées intactes, textes longs coupés dans la liste et visibles en entier.

**Structure**
- Colonnes avec type, NULL, défaut, extra, clé et commentaire.
- Ajouter, modifier, déplacer (FIRST / AFTER) et supprimer des colonnes.
- Index : ajouter INDEX, UNIQUE, FULLTEXT ou PRIMARY KEY, supprimer.
- Clés étrangères : ajout avec règles ON DELETE / ON UPDATE, suppression, accès à la table référencée.

**Console SQL**
- Éditeur avec coloration SQL, Ctrl + Entrée pour exécuter.
- Plusieurs requêtes d'un coup, découpées comme le client mysql (guillemets, commentaires et `DELIMITER` pour les triggers et procédures).
- Grille de résultat par requête, lignes modifiées, nouvel id, durée, erreurs sous la requête fautive.
- Modèles prêts (SELECT, INSERT, UPDATE, DELETE, COUNT, CREATE) et historique par base.

**Import et export**
- Import de dumps `.sql` et `.sql.gz` (phpMyAdmin, mysqldump, Adminer…), ou d'un CSV dans une table (séparateur détecté, ligne d'en-tête).
- Export de toute la base ou des tables choisies en SQL (structure, données, DROP IF EXISTS, triggers), ou d'une table en CSV ou JSON, compressé en option. Les exports sont envoyés au fil de l'eau : la taille n'a pas d'importance.

**Infos**
- Version du serveur, taille des données et des index, interclassement, connexion, privilèges, triggers, procédures et requêtes en cours.

Chaque modification est inscrite dans le **journal d'activité** du serveur. Anglais et français inclus.

## Sécurité

- Chaque requête passe par **l'utilisateur MySQL de la base elle-même**, jamais par le compte admin de l'hôte. MySQL garde donc chaque requête dans cette base, quoi qu'on tape.
- La page demande les permissions **Voir les bases** et **Voir le mot de passe des bases** : quelqu'un qui voit le mot de passe pourrait déjà se connecter avec n'importe quel client.
- Sans **Modifier les bases**, tout est en lecture seule : aucun bouton de modification, et seules les requêtes de lecture (SELECT, SHOW, EXPLAIN…) passent dans la console.
- Les liens d'export sont signés, expirent après 5 minutes et ne marchent que pour l'utilisateur qui les a créés.
- Les dumps qui essaient de changer de base (`USE`, `CREATE DATABASE`) restent dans la base choisie.

## Permissions

Le plugin ajoute ses propres permissions de sous-utilisateur dans **Serveur → Utilisateurs**, à côté de celles du panel. Chacune s'ajoute aux permissions bases de données du panel : les deux sont nécessaires. Le propriétaire du serveur et les admins les ont toujours.

| Permission | Permet | Demande aussi |
| --- | --- | --- |
| `database-manager.view` | Ouvrir le gestionnaire, parcourir tables et lignes | Base de données : lire et voir le mot de passe |
| `database-manager.export` | Télécharger des exports | |
| `database-manager.sql` | Console SQL (lecture seule sans `edit`) | |
| `database-manager.edit` | Modifier lignes, tables, colonnes, index, clés étrangères | Base de données : modifier |
| `database-manager.import` | Importer des fichiers .sql et .csv | Base de données : modifier |

Les sous-utilisateurs existants doivent recevoir ces permissions pour utiliser le gestionnaire.

## Pelican MCP

Avec le plugin [Pelican MCP](https://github.com/olligatorugef/pelican_mcp) installé, les assistants IA connectés à votre panel ont aussi des outils SQL. Ils s'ajoutent par le point d'extension documenté de ce plugin, sans rien y modifier, et suivent les mêmes règles que la page (utilisateur de la base, permissions, journal d'activité). Ils demandent le scope `databases`.

| Outil | |
| --- | --- |
| `db_tables` | Tables et vues avec lignes, taille et moteur |
| `db_describe` | Colonnes, clé primaire, index, clés étrangères et `CREATE` d'une table |
| `db_rows` | Lignes d'une table, avec filtre, tri, limite et décalage optionnels |
| `db_query` | SQL en lecture seule (SELECT, SHOW, EXPLAIN…), avec `database-manager.sql` |
| `db_execute` | N'importe quel SQL, avec `database-manager.sql`, `database-manager.edit` et « Base de données : modifier » ; noté dans le journal d'activité |

Exemple en mode compact : `db_rows({server: "a1b2c3d4", database: "s1_boutique", table: "commandes", where: "statut = 'payee'", order_by: "id", desc: true, limit: 10})`

## Installation

1. Dans le panel : **Admin → Plugins → Importer**, puis donnez le zip d'une release (ou l'URL de ce dépôt).
2. Activez le plugin. La page apparaît dans chaque serveur qui a une base.

L'hôte de base de données doit accepter les connexions du panel pour l'utilisateur de la base (réglage *Connexions depuis* de la base, `%` par défaut).

## Réglages

Dans `config/database-manager.php` ou le fichier `.env` :

| Réglage | Défaut | |
| --- | --- | --- |
| `DATABASE_MANAGER_MAX_RESULT_ROWS` | 1000 | Lignes renvoyées par une requête dans la console |
| `DATABASE_MANAGER_QUERY_TIMEOUT` | 30 | Durée max d'un SELECT, en secondes (0 = illimité) |
| `DATABASE_MANAGER_CONNECT_TIMEOUT` | 5 | Secondes d'attente de l'hôte de base |
| `DATABASE_MANAGER_MAX_IMPORT_MB` | 64 | Import le plus gros (la limite d'upload de PHP s'applique aussi) |

## Licence

MIT
