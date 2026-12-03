# Store-ready releases

Releases carry the details music stores ask for, so they can later go out through a distribution partner. Nothing is sent to stores yet, and none of this holds back publishing on Toneflix Music.

## What a release keeps

| Field | Where | Notes |
| --- | --- | --- |
| `upc` | release | 12 or 13 digits with a valid check digit; one release per UPC |
| `pline`, `cline` | release | ℗ (sound recording) and © (artwork and text) owners |
| `language` | release, track | ISO 639 code, `zxx` for no lyrics |
| `isrc` | track | Like `USS1Z2600001`; the same recording keeps its ISRC across releases |
| `iswc` | track | Like `T-034.524.680-1`, checked by its check digit |
| `contributors` | track | `{name, role}` in order; roles in `App\Enums\ContributorRole` |

Codes are stored upper case without separators (`App\Services\Releases\StoreCodes`). The release form sends tracks' `contributors` only when it edits them; leaving the key out keeps what the track has, and an empty value clears them.

## Readiness

`GET /api/creator/releases/{release}/store-readiness` (owner only) runs `App\Services\Releases\StoreReadiness`:

```json
{
  "data": {
    "ready": false,
    "passed": 11,
    "total": 14,
    "checks": [
      { "key": "upc", "label": "UPC", "passed": false, "tab": "meta", "hint": "The release barcode, 12 or 13 digits.", "trackId": null, "trackTitle": null }
    ]
  }
}
```

Release checks: title, primary artist, genre, artwork, record label, ℗ line, © line, release date, language, UPC (valid and unused) and at least one track. Each track needs a valid ISRC that no other account and no other track of the release uses, a composer credit, and audio. `tab` names the release form step to fix it in. Tracks are checked in batches of 100.
