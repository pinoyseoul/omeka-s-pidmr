# EOSC PIDMR for Omeka S

[![DOI](https://zenodo.org/badge/DOI/10.5281/zenodo.25638347.svg)](https://doi.org/10.5281/zenodo.25638347)

[![License: GPL v3](https://img.shields.io/badge/License-GPLv3-blue.svg)](LICENSE)
[![Omeka S](https://img.shields.io/badge/Omeka%20S-%5E4.0.0-1f6feb.svg)](https://omeka.org/s/)
[![EOSC PIDMR](https://img.shields.io/badge/EOSC-PIDMR%2050%2B%20Providers-339933.svg)](https://faircore4eosc.eu/eosc-core-components/eosc-pid-meta-resolver-pidmr)

Turn plain-text persistent identifiers in your Omeka S collections into working links to the official record, metadata, and source files using the free European **EOSC PID Meta Resolver (PIDMR)**.

## Why Museums, Libraries, and Archives Use This Module

Many Omeka S collections already have DOIs, ARKs, ISBNs, ISSNs, GND numbers, or Handles typed into Dublin Core **Identifier** (`dcterms:identifier`), yet Omeka S displays them as plain, unclickable text.

- **Works with 50+ Identifier Systems:** Recognizes and resolves identifiers across libraries, museums, archives, research repositories, film/music registries, and software archives.
- **Complements the Official Persistent Identifiers Module:** Omeka S's official `PersistentIdentifiers` module focuses on minting local ARKs and DataCite DOIs. This module works right alongside it to resolve and verify external identifiers already in your catalog.
- **Easy Drop-In Install:** No database tables, no command-line setup, and no external PHP packages required. Upload the folder and click Install.
- **Keeps Your Public Site Fast:** Caches resolved links for 24 hours, ignores local accession numbers (like `Box 4, Folder 12`), and automatically falls back to standard resolvers if an upstream service is slow or offline.
- **Better Discovery for Citation Tools:** Adds standard citation and metadata `<link>` tags (`cite-as` and `describedby`) to public item pages so library crawlers and citation managers can find the authoritative record.

## Supported Collections & Identifier Systems

| Collection Type | Supported Identifiers |
| :--- | :--- |
| **Museums, Archives & Libraries** | ARK, Handle, ePIC, URN:NBN (`de`, `ch`, `fi`, `nl`), GND, LCCN, GDZ |
| **Books & Journals** | ISBN-10, ISBN-13, ISSN |
| **Research & Datasets** | DOI, DataCite, Crossref, Zenodo, arXiv, HAL, PubMed, PMCID, RAiD |
| **Film, Music & Creative Media** | ISAN, EIDR, ISMN, ISRC |
| **People & Organizations** | ORCID, ROR, ISNI, Wikidata |
| **Software & Code** | Software Heritage (`SWHID`), swMATH |

## Installation

### Option 1: Upload ZIP (No Command Line)

1. Download the repository ZIP from GitHub and unzip it.
2. Rename the unzipped folder from `omeka-s-pidmr-main` to **`Pidmr`** (Omeka S requires the folder name to match the module name).
3. Upload the `Pidmr` folder into your Omeka S `/modules/` directory.
4. In the Omeka S admin dashboard, go to **Modules** and click **Install** next to **EOSC PIDMR**.

### Option 2: Git Clone

```bash
cd /path/to/omeka-s/modules
git clone https://github.com/pinoyseoul/omeka-s-pidmr.git Pidmr
```

Then go to **Admin -> Modules** and click **Install**.

## Settings

After installing, click **Configure** next to **EOSC PIDMR** in the Modules list:

| Setting | Default | What It Does |
| :--- | :--- | :--- |
| **Properties to Scan for PIDs** | `dcterms:identifier, bibo:doi, bibo:isbn, bibo:issn` | Choose which metadata fields the module checks for persistent identifiers. |
| **Show Resolved PID Links on Public Item Pages** | On | Displays clickable **Landing Page**, **Metadata**, and **Resource** links on public item pages. |
| **Emit FAIR Signposting Links** | On | Adds hidden citation and metadata links to the page header for crawlers and citation tools. |
| **Resolution Cache TTL (hours)** | `24` | How long resolved links are cached so public pages load quickly (set `0` to disable). |
| **Primary EOSC PIDMR API URL** | `https://api.pidmr.argo.grnet.gr` | Main EOSC PIDMR service URL. |
| **Fallback PIDMR API URL** | `https://api.pidmr.devel.argo.grnet.gr` | Backup PIDMR service used automatically if the primary service is unavailable. |
| **Optional Custom Resolver URL** | *(blank)* | Optional third resolver URL if your institution runs a custom PIDMR-compatible resolver. |
| **HTTP Timeout (seconds)** | `5` | Maximum wait time before falling back, so a slow external server never stalls your site. |
| **Enable Direct Canonical Fallback** | On | Falls back to standard public resolvers (`doi.org`, `n2t.net`, `hdl.handle.net`, `isbn.de`, etc.) if PIDMR is unreachable. |

## For Developers

### Using in Custom Themes

You can call the view helper directly inside any Omeka S theme `.phtml` template:

```php
$resolved = $this->pidmrResolve('10.5281/zenodo.11192206');
// Returns ['pid', 'provider', 'status', 'fallback', 'landingpage', 'metadata', 'resource']
```

### Running Unit Tests

Requires PHP 8.1 or newer (no Composer or Omeka S installation needed):

```bash
php tests/PidmrClientTest.php
```

## License

GNU General Public License v3.0 or later (`GPL-3.0-or-later`), matching Omeka S core and official modules. See [LICENSE](LICENSE). Software metadata is available in [codemeta.json](codemeta.json).
