# ADR 0045: The gallery is a set of real albums, and inner pages share one hero

- **Status:** Accepted
- **Date:** 2026-12
- **Supersedes:** the gallery layout in ADR 0042 (the shelf of books and one long page)

## Context

The owner found the gallery's shelf of photo books, the partner page's dark collage hero and the project record's full-bleed photo hero "do not cut it and do not match or flow with Afrovanguard". The site already has a house hero, on About, Projects and People:
- sand with contour lines and a breadcrumb;
- a large serif title on the left;
- the lede and two buttons on the right;
- optionally a strip of photographs on the bottom edge.

Photo services and printed photo books (Google Photos, Apple Photos, Flickr albums) share a pattern:
- an album index of covers;
- each album its own page with a cover, title, date, place and story;
- every photograph whole at its own shape, in justified rows;
- a full-screen viewer.

## Decision

- **One hero.** `assets/site/pagehero.css` (`.ph`) is the house hero as a shared component, used by the gallery, each album, the partner page and each project record.
- **Album index.** `/gallery/` lists every album as a cover (the cover photograph and two more), newest first. The initiative filters appear only with script.
- **Album pages.** Each album has its own page, `/gallery/<a|p><id>-<slug>/` (`gallery/album.php`, rewritten in `.htaccess` and `router.php`). Any other address for it 301s to that one.
  - Its photographs are laid out in justified rows at their own shape. `Gallery::size` reads the file's dimensions, and `gallery.js` corrects the shape for remote files. Nothing is cropped.
  - Any photograph opens the existing viewer at itself. "Play as a slideshow" starts only when pressed.
  - Newer and older albums are linked at the foot. Album pages are in the sitemap, with ImageGallery JSON-LD.
- **Project records.** A project record links to its album.

## Consequences

`.htaccess` changes and must be uploaded. Old `/gallery/#p1` anchors land on the index. The viewer data on an album page is that album only.
