# Changelog

Alle nennenswerten Änderungen an diesem Projekt werden hier dokumentiert.
Das Format orientiert sich an [Keep a Changelog](https://keepachangelog.com/de/1.1.0/),
die Versionierung folgt [Semantic Versioning](https://semver.org/lang/de/).

## [Unreleased]

### Hinzugefügt
- Bundle-Gerüst für Contao 4.13, 5.3 und 5.7 (MIT-Lizenz, CI mit PHPUnit und PHPStan).
- `contao:agent:content:list --page=<id|alias> [--excerpt=200]`: Inhaltselemente einer Seite je Artikel
  mit Textauszug als JSON, nur lesend.
