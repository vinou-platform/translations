# Vinou - Translations library

The lookup library for the texts of the Vinou platform. The texts themselves are maintained in
[translate.vinou.de](https://translate.vinou.de) and are not part of this package, see
[6. Where the texts come from](#6-where-the-texts-come-from). Chapters 2 to 4 document the rules the keys follow.

### Table of contents

- [1. Contribution](#1-contribution)
- [2. Coding Guidelines](#2-coding-guidelines)
- [3. Standard object keys](#3-standard-object-keys)
- [4. Object example](#4-object-example)
- [5. Twig extension](#5-twig-extension)
- [6. Where the texts come from](#6-where-the-texts-come-from)
- [Provider](#provider)

## 1. Contribution

Texts are changed in translate.vinou.de, not in this repository. Questions: kontakt@vinou.de.

## 2. Coding Guidelines

1. If A key is used for an array of keys it is always plural, for example countries or wineRegions
2. If A key identifies an Object or only a String it is always singular, for example wine, product, bundle
3. All identifiers have to be lowerCamelCase. Hyphens, underscores or other separators are not allowed. In special cases ids may be used when translation represents static database objects like grapeTypes.
4. If an object is used in more than two other objects, it may be defined under the general object
5. If an object containes multiple static options the values should be defined in the parent object as array, for example: the product object has a field type with 3 static options, the options should be defined as "types" in object "product".
6. All keys should be in alpha numerical order, except properties of base objects (see below).

```json
"product": {
  "fields": {
    "type": "Type of product"
  },
  "types": {
    "optionOne": "Option 1",
    "optionTwo": "Option 2",
    "optionThree": "Option 3"
  }
}
``` 

## 3. Standard object keys

Each object may define certain standard keys shown below in preferred definition order.

|key                  |description                 |
|:--------------------|:---------------------------|
|name|Singular and plural names of an entity|
|actions|Special actions available for this object. Actions may be defined as single string or object of the following form:|
|actions.[ACTION].main|First line of action button in application|
|actions.[ACTION].sub|Second line of action button in application|
|fields|Field indentifiers normally a string directly used as label|
|fields.[FIELD].label|Label for form field if more than a label is defined for a field|
|fields.[FIELD].placeholder|Placeholder for form field|
|fields.[FIELD].hint|Special hint for a form field|
|fieldSets|Form areas to devide fields into seperate sections|
|views|Special defined views like pages, tabs, ...|
|filters|Filter properties used in view, tab oder fieldSet|
|dialogs|Dialog texts regarding this object|
|toasts|Toasts regarding this object. Toast keys shall be defined in past tense for standard toasts or present tense followed by "Error" for error toasts|
|hints|Hints for this object in views, tabs, fieldsets|
|[xyzTypes]|Object related types or categories|

## 4. Object example

```json
"bundle": {
  "name": {
    "singular": "Weinpaket",
    "plural": "Weinpakete"
  },
  "actions": {
    "addItem": "+ Artikel hinzufügen",
    "create": {
      "main": "Neues Weinpaket",
      "sub": "anlegen"
    }
  },
  "fields": {
    "active": "aktiv",
    "articleNumber": {
      "label": "Art.-Nr.",
      "placeholder": "SKU 000 - 0000000"
    },
    "category": "Kategorie",
    "description": "Beschreibung",
    "sorting": "Manueller Sortierindex (z.B. für den Shop)"
  },
  "fieldSets": {
    "facts": "Daten & Fakten",
    "general": "Allgemeines",
    "items": "Artikel"
  },
  "views": {
    "create": {
      "title": "Neues Weinpaket erstellen"
    },
    "files": {
      "title": "Dateien",
      "empty": "Es liegen keine {label} zu diesem Weinpaket vor."
    }
  },
  "filters": {
    "category": {
      "label": "Kategorie auswählen",
      "none": "Pakete ohne Kategorie anzeigen"
    },
    "search": {
      "placeholder": "z.B. Name, Beschreibung"
    },
  },
  "dialogs": {
    "delete": "Möchtest Du dieses Weinpaket wirklich löschen?"
  },
  "toasts": {
    "changed": "Weinpaket geändert!",
    "changeError": "Weinpaket konnte nicht geändert werden!",
    "created": "Weinpaket angelegt!",
    "createError": "Weinpaket konnte nicht angelegt werden!",
    "deleted": "Weinpaket gelöscht!",
    "deleteError": "Weinpaket konnte nicht gelöscht werden!",
    "imageDeleted": "Bild zum Weinpaket gelöscht",
    "imageUploaded": "Bild zum Weinpaket hochgeladen!"
  },
  "hints": {
    "imageSize": "<b>Empfehlung für optimale Darstellung</b><br>Abmessungen: 1500x1500px<br/>Datei-Format: .png (freigestellt)"
  },
  "packageTypes": {
    "mixed": "Gemischt",
    "surprise": "Überaschungspaket",
    "wineOnly": "Nur Wein",
  }
}
```

## 5. Twig Extension

This library also contains a Twig extension. To implement this extension you can use this code.
```php
  $languageKey = 'de';
  $twig = new \Twig\Environment();
  $twig->addExtension(new \Vinou\Translations\TwigExtension($languageKey));
```

Afterwards you can use the translate filter in your template like this:
```twig
  <p id="wine">
    <a class="action-button">
      <span class="main">{{ 'wine.actions.create.main' | translate }}</span>
      <span class="sub">{{ 'wine.actions.create.sub' | translate }}</span>
    </a>
  </p>
```

## 6. Where the texts come from

Since 5.0.0 this package contains **no texts**. They are maintained in
[translate.vinou.de](https://translate.vinou.de); the library keeps a local copy and
refreshes it from an ordered list of sources. Call once at bootstrap:

```php
\Vinou\Translations\Utilities\Translation::useService([
    'sources'  => [
        'https://translate.vinou.de',          // asked first
        'https://api.vinou.de/localization',   // asked if the first one fails
    ],
    'cacheDir' => __DIR__ . '/var/translations', // must be writable
    'ttl'      => 3600, // seconds without asking a source
    'timeout'  => 2,    // seconds per request
    'client'   => 'shop.example.com',
]);
```

Order of every lookup:

1. **Local copy** (a PHP file, kept by the opcache). It never expires, it only gets refreshed.
2. No copy, or the copy is older than `ttl`: one process asks the **first source**
   (`If-None-Match`, unchanged costs a `304` and no data).
3. If that source is down, slow or answers garbage: the **next source**.
4. No source answers: the previous copy stays, next try after `retryAfter` (300 s).
   Without any copy `get()` returns `null`, the lookups `false`, and the next try follows after
   `retryWithoutCopy` (30 s).

Requests are made with the curl extension only (PHP streams depend on `allow_url_fopen`).

A source is a base url that answers `GET <base>/<lang>` with the dictionary as JSON. The
library does not know what is behind it. Shops use the service and the Vinou API as
sources; the Vinou API itself uses the service as its only source, so nothing is circular.

An application that must never be without texts can add `'seedDir' => '/path'` with
`<lang>.json` files of its own. They become the start copy if there is no copy and no
source answers, and are never used again afterwards.

Without `useService()` there are no texts. `vinou/api-connector` (3.6.0 and
later) calls it itself and keeps the copy in `var/translations`.

### Fetch on demand

```bash
vendor/bin/translations-pull                 # sources as above, target <project>/var/translations
vendor/bin/translations-pull --cache-dir=/path --source=https://translate.vinou.de --lang=de,en
```

Asks the sources regardless of `ttl`; exit code 1 if a language has no copy at all. As
composer command in a project:

```json
"scripts": { "translations:fetch": "translations-pull" }
```

`composer translations:fetch` in a deployment, before the page cache is cleared, makes sure
the first visitor after the deployment already finds the texts.

`Translation::getService()->status([...])` reports source, time and errors per language.

Requires PHP 8.2. Tests (no dependencies): `composer test`.

## Provider

This Library is developed by the Vinou GmbH.

![](http://static.vinou.io/brand/logo/red.svg)

Vinou GmbH<br> 
Justus-von-Liebig-Straße 9e<br>
55232 Alzey<br>
E-Mail: [kontakt@vinou.de](mailto:kontakt@vinou.de)<br>
Phone: [+49 6131 6245390](tel:+4961316245390)
