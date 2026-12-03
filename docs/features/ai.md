# AI tools and credits

The studio's AI panel can **generate music** from a prompt and **split a track into stems**, the DAW can **rewrite a section of a stem** from a prompt, the lyric sheet can **write out the lyrics** sung on a stem, and every artwork upload can **draw artwork** from a prompt. They run on three engines, [Replicate](https://replicate.com) (the default for everything), [Suno](#suno) (optional, for music and stems) and [Cloudflare Workers AI](#cloudflare-workers-ai) (optional, for music, lyrics, artwork, Composer and the AI moderator), and are paid for with AI credits. Released tracks also get their lyrics written out automatically, paid for by the app (see [Lyrics](#lyrics)).

## Setup

1. Set `REPLICATE_API_TOKEN` in the API's `.env`, `SUNO_API_KEY` to use Suno, and `CLOUDFLARE_ACCOUNT_ID` with `CLOUDFLARE_API_TOKEN` to use Workers AI. Replicate allows only 6 new predictions a minute with a burst of 1 while the account has under $5 of credit or no payment method, which throttles the split that follows a song. Add a payment method and turn on auto-reload. Throttled requests wait and are tried again up to 3 times.
2. Keep a queue worker running. Each AI request is a queued `RunAiJob` that can take up to 25 minutes.
3. Keep the scheduler running. `ai:sweep` refunds jobs that stopped without finishing.
4. On `/admin/ai` (needs `manage-configuration`), check that AI Tools is on and set prices.
5. Give plans the `ai_tools` feature and a monthly `ai_credits` amount at `/admin/plans`. Premium starts with AI tools and 100 credits a month.

The tools stay hidden unless admins turned them on, an engine's key is set, and the person's plan includes `ai_tools`. A tool whose engine has no key turns requests away before any credits are taken.

## Models

| Task | Default model | Change with |
| --- | --- | --- |
| Music generation | `elevenlabs/music` | "Music model" on `/admin/ai` (`REPLICATE_MUSIC_MODEL` sets the default) |
| Stem separation | `ryan5453/demucs` | "Stem split engine" on `/admin/ai` (Demucs or Suno); `REPLICATE_STEMS_MODEL` |
| Lyrics transcription | `openai/whisper` (large-v3) | "Lyrics engine" on `/admin/ai` (Replicate or Workers AI); `REPLICATE_LYRICS_MODEL`, `CLOUDFLARE_LYRICS_MODEL` |
| Artwork | `black-forest-labs/flux-schnell` | "Artwork engine" on `/admin/ai` (Replicate or Workers AI); `REPLICATE_ARTWORK_MODEL`, `CLOUDFLARE_ARTWORK_MODEL` |

Generated music is added to the project track as a stem, or split into stems first if the person asks.

### Music models

Admins pick one music model on `/admin/ai`, and each has its own credit price. A job keeps the model and price it started with.

| Model | Credits (default) | Length | Lyrics | Reference audio |
| --- | --- | --- | --- | --- |
| `elevenlabs/music` | 5 per 10 seconds | Chosen, up to 5 min | In the prompt | No |
| `minimax/music-2.5` | 30 per song | Model decides, up to about 5 min | Required, up to 3500 characters | No |
| `minimax/music-1.5` | 10 per song | Model decides, up to 4 min | Required, 10 to 600 characters | Song, voice or instrumental, over 15 s |
| `stability-ai/stable-audio-2.5` | 40 per track | Chosen, up to 190 s | No vocals | No |
| `suno/music` (Suno engine) | 12 per song | Chosen on v5.5 and v6, 10 s to 5 min | Optional, up to 5000 characters; Suno writes them when left out | Song, over 6 s |
| `elevenlabs/music-v2` (Workers AI) | 5 per 10 seconds | Chosen, up to the longest generated track | In the prompt | No |
| `minimax/music-2.6` (Workers AI) | 30 per song | Model decides | Optional, up to 3500 characters; MiniMax writes them when left out | No |

- MiniMax 2.5 is asked for lossless WAV. WAV output is split as it is and stored once as a 320 kbps MP3.
- A reference is a stem on the track (`reference_stem_id`) or an uploaded MP3 or WAV up to 20 MB (`reference`), with `reference_kind`. Uploads wait on the uploads disk under `ai/references/` and are deleted once the job has run.
- Models are classes in `App\Services\Ai\Music`. `MusicModel` holds what every model shares; `ReplicateMusic` runs a Replicate model through the Laravel AI SDK, `SunoMusic` runs Suno, and `CloudflareMusic` runs a Workers AI partner model. A subclass sets its id, engine, credit setting, pricing, the form rules, how the form maps to the model's inputs and how a song is made (`generate()`). Add one to `MusicModel::MODELS` and its credit setting to `AiSettings::FIELDS`.
- The default prices are rough, since Replicate doesn't publish all of these. Check the cost of a run on Replicate and adjust.
- Licensing: ElevenLabs Music is cleared for commercial use under its music terms, and Stable Audio is trained on licensed music. MiniMax's terms only say the customer owns outputs "to the extent permitted by law", with no explicit commercial grant. Demucs and Whisper are MIT.

## Suno

Suno is an optional second engine, through [sunoapi.org](https://sunoapi.org). Replicate stays the default for every tool; admins switch music to Suno with "Music model" and stems with "Stem split engine" on `/admin/ai`.

- **Not Suno itself.** sunoapi.org is a reseller run by MIRA MUSE LLC; Suno has no public API. Its terms say nothing about who owns generated songs, so treat Suno output like MiniMax's for anything sold.
- **Model version.** "Suno model version" picks v6, v5.5 (default), v5 or v4.5. Only v6 and v5.5 follow the requested length. A job keeps the version it started with (`input.suno_version`).
- **Lyrics.** With lyrics, or for an instrumental, the prompt is the style. Without lyrics Suno writes them from the prompt, and a reference song can guide it (the requested length is then up to Suno).
- **Two versions.** Every request makes two versions at one price. With "Keep both Suno versions" off, only the first is kept. With it on, both are stored under `ai/versions/{job}` and the job lists them (`versions`, each with a signed `url` that plays it for 6 hours). The owner picks one with `POST /api/creator/ai/jobs/{job}/versions/{index}`; it goes on the track (split into stems if asked) through the queued `AddMusicVersion` job, and the other is deleted. `ai:sweep` deletes versions nobody picked after 7 days.
- **Stems.** Suno splits into vocals and instrumental, or up to 12 stems ("Suno stems"). A song Suno made is split by its Suno id; other audio is uploaded to sunoapi.org's file host first (kept 3 days). Parts come back as MP3 and are stored as they are.
- **Polling.** Suno requires a callback URL for every task. It points at `POST /api/ai/suno/callback`, which only answers, because callbacks carry no signature. Jobs poll Suno every 5 seconds instead, up to `SUNO_TIMEOUT`.
- **Prices.** A Suno credit costs $0.005. A song request is 12 Suno credits (about $0.06), vocals/instrumental 10 ($0.05), 12 stems 50 ($0.25). Default AI credit prices keep the usual margin: 12 per song, 50 per Suno split. sunoapi.org allows 20 requests per 10 seconds.

## Section edits

In the DAW, people select a part of a stem, choose **Edit with AI** and describe the change, with optional lyrics for that part. `POST /api/creator/projects/{project}/tracks/{track}/stems/{stem}/edit` takes `prompt`, `lyrics`, and `start`/`end` in seconds of the stem's audio file, and starts an `edit` job for "Section edit credits" (5 by default).

- **Engine.** Only Suno can rewrite part of existing audio: its replace section call takes uploaded audio and a start and end time. The Replicate and Workers AI music models only make new music. Editors implement `App\Services\Ai\Edit\SectionEditor` and are listed in `EditSection::EDITORS`.
- **Limits.** Suno rewrites at least 10 seconds and at most half of what it's given. `EditWindow` widens the selection (plus 60 ms for crossfades) to 10 seconds and sends up to 10 seconds of audio on each side, so a stem needs at least 20 seconds of audio and a selection can be at most about half of it. The API answers 422 before charging when a selection doesn't fit.
- **Splicing.** FFmpeg cuts the clip, and after Suno answers it takes the rewritten part back out, stretched in time (pitch kept) to its original length when Suno's clip came back longer or shorter, and splices only the selected part into the stem with 60 ms crossfades.
- **Result.** The edit goes on the track as a new stem, "Title (AI edit)", with the original's place, clips, volume and effects, and the original is muted. Version history can undo it.

## Sung vocals

A `vocals` job sings lyrics over a track's preview mix, for songs whose beat the content agent wrote as notes. `App\Services\Ai\Tasks\AddVocals` uploads the mix to Suno's add vocals call (`api/v1/generate/add-vocals`) with the lyrics, style, title and vocal gender, then splits the first song it makes with `separate_vocal` and adds only the vocals to the track as a **Vocals** stem from 0 seconds. It costs "Sung vocals credits" (22 by default: a Suno song at about $0.06 and a vocal split at about $0.05). A track without a preview mix fails the job, and the credits go back.

## Artwork

Project, release, track and artist forms have a **Generate with AI** button beside the image upload. People describe the picture, pick one of the images it draws, and the form saves it like an uploaded image.

- **API.** `POST /api/creator/ai/artwork` takes `kind` (`project`, `release`, `track`, `song`, `artist` or `artist_cover`), `prompt`, and optionally the `title`, `artist` and `genre` of what it's for. It starts an `artwork` job (no project track) for "Artwork credits" (3 by default). `GET /api/creator/ai/artwork?kind=` lists the person's latest artwork jobs.
- **Images.** A job draws "Artwork images per request" images (4 by default, at most 4). `App\Enums\ArtworkKind` sets the shape (square, or 2:1 for artist covers) and turns the prompt into one for the model with the genre. Titles and names stay out of it, because the model writes quoted words onto the image. The images are cropped to shape, stored as JPEGs under `ai/artwork/{job}` and listed on the job as `images`, each with a signed `url` that works for a day. `ai:sweep` deletes them after 7 days.
- **Engines.** FLUX.1 [schnell] on Replicate draws all images in one run, about $0.003 each. On Workers AI it draws one square image per run. Models implement `App\Services\Ai\Artwork\ArtworkModel` and are listed in `GenerateArtwork::MODELS`. FLUX.1 [schnell] is Apache-2.0.
- **Other forms.** The app's `AiArtworkButton` component works for any form with an image: it takes the kind and the form's title, artist and genre, and emits the picked image as a `File`.

## Music videos

Creators make a music video for a released track they own in two steps: a storyboard to check, then the render.

- **Storyboard.** `POST /api/creator/tracks/{track}/videos` takes `ratio` (`16:9` by default, `9:16` or `1:1`), an optional `brief`, and an optional `photo` with `consent`. It starts a `video_storyboard` job for its style's storyboard credits per started minute: in `legacy`, "Music video storyboard credits per minute" (20 by default). The Composer writing model plans a look and a shot list from the timed lyrics (`ScenePlanner`); `ShotList` cuts it on the beat (from the track's BPM) into 2 to 8 second shots covering the whole song. The planner also names the video's characters (the singer first, at most 4, `music_video_characters`) and tags each shot with the ones seen in it. Seedream 4 first draws a character sheet for each (front, side, back and face on grey), then a still per shot (about $0.03 each) with the sheets of the shot's characters as reference images, so people look the same from shot to shot. The singer's sheet follows the portrait: the uploaded photo, else the picture of the track's main artist when the creator manages that artist. Creators on plans with `video_own_photos` can instead send their own sheets as `characters[i][name|description|singer|sheet]` (at most 4, exactly one `singer`, with `consent`, not together with `photo`). Those are stored with `provided: true`, the planner uses only that cast, and no sheets are drawn. The video's `characters` come back with a signed `sheetUrl`, and each shot lists its `characters` keys.
- **Saved characters.** Creators keep characters to cast again (`video_characters`, at most 40 each). `POST /api/creator/videos/{video}/characters/{character}/keep` saves one from a video's cast with a copy of its sheet (saving it again returns the same one), and the video's characters return `savedId`. On plans with `video_own_photos`, `POST /api/creator/video-characters` saves the creator's own sheet (`name`, `description`, `sheet`, `consent`) as `uploaded: true`. `GET /api/creator/video-characters` lists them newest first (`name`, `description`, `uploaded`, signed `sheetUrl`) with `ownPhotos`; `PUT` and `DELETE /api/creator/video-characters/{character}` rename and remove one, and videos keep their own copies. A new video takes `saved[i][id|singer]` (at most one `singer` across the whole cast, and uploaded ones only on plans with `video_own_photos`); the sheets are copied into the video as `provided` characters and none of them are drawn. When none of the picks sings, the planner adds the singer and draws their sheet from the portrait as usual, and the cast stays within 4 with the singer. `videos:prune-files` also deletes the character folders (`ai/characters/{user}`) of deleted accounts.
- **Styles.** `mode` picks how the storyboard is planned. `locations` (the default) shoots the video in 2 or 3 locations, like most music videos (`LocationPlanner`): each location has one singing frame and one or two b-roll frames, at most 3 locations and 3 frames each. Every shot starts from one of its location's frames with its own camera move and action. Shots of the same frame share one still, so a video draws about 9 stills, whatever its length. The cast is the singer and at most one other character. It costs "Music video location storyboard credits per minute" (6 by default). The video returns `locations` (`key`, `name`, `setting`), and each shot returns its `location` and `frame`. A shot that would start from the same frame as the one before it moves to the location's least recently used frame. `legacy` keeps the story storyboard below, with a new scene every few seconds and its own still per shot. Videos made before the styles existed are `legacy`.
- **Changes.** Shots can be changed while the video is a storyboard and after it is ready (`status: ready`), never while a job runs. `PUT /api/creator/videos/{video}/shots/{shot}` changes a shot's `prompt`; the take it played is kept, and the next save renders a new clip from its still. `PUT /api/creator/videos/{video}/shots` saves the editor's whole strip: `shots[]` in order, each an existing `id` or a `copy_of` another shot (a split), with `start`, `end`, and optionally `take_id`, `offset` and `motion`. The shots must cover the song from 0 to its end with no gaps, each at least 1 second; shots left out are removed (a merge). A take can be any take of the video. A changed video reports `edited: true` until it is saved, and `DELETE /api/creator/videos/{video}/edit` puts the shots back as the finished video's `cut` has them. The video returns its `takes` (newest first, with `shotId`, `length`, `syncedFrom`, `syncedTo` and `clipUrl`) for the editor's take picker.
- **New stills.** `POST /api/creator/videos/{video}/shots/{shot}/still` draws a new still for one shot from its prompt and the video's character sheets, for `ai_video_storyboard_credits` × the shot's seconds / 60 (at least 1). The shot reports `drawing: true` until the still is in, and then needs a new clip. A failed still is refunded and the old one stays. Saving and Discard changes wait while a still is drawing.
- **Own clips and images.** On plans with `video_own_photos`, `POST /api/creator/videos/{video}/shots/{shot}/takes` takes a `file` (MP4, MOV or WebM clip, or a JPEG, PNG or WebP image, up to 100 MB) and `consent`. A clip is cropped to the video's size, cut to its first 60 seconds without sound, and kept as an `upload` take the shot plays; an image becomes the shot's still with a slow zoom in. Uploads are free and return the whole video. An uploaded take on a singing shot isn't lip-synced, so it follows the b-roll length rule.
- **Takes.** Every clip rendered for a shot is a take (`music_video_takes`). A shot plays one take from an in-point (`offset`), or its still with a slow `zoom_in`, `zoom_out` or `pan` (`motion`). A singing take remembers the song seconds it was lip-synced to (`synced_from`, `synced_to`), and is cut where the shot's lines fall in it. A shot needs a new clip (`rendered: false`) when it has no take, a singing shot sits outside its take's lines, or a b-roll take is more than a second shorter than the shot. Each shot keeps its newest 3 earlier takes beside the ones in use (played by a shot or in the finished video's cut); older takes, takes of removed shots and stills nothing uses are deleted with their files. Shots return `takeId`, `clipUrl`, `offset` and `motion`.
- **Storyboard failures.** Stills that come back are kept when others fail, and Replicate 5xx answers are retried a few times before a still counts as failed. A failed storyboard (`status: failed`) can be retried with `POST /api/creator/videos/{video}/storyboard`: it keeps the planned shots and their stills, draws only the missing ones and charges that share of the storyboard price. Shots that share a frame count as one still. A video that failed before any shots were planned is planned afresh at full price.
- **Render.** `POST /api/creator/videos/{video}/render` starts a `video_render` job. Singing shots go through p-video-2-pro-avatar with the shot's part of the vocal (split with Demucs); b-roll goes through "Music video b-roll model" (p-video by default, Seedance 1 Pro Fast or Wan 2.2 i2v fast). Clips run five at a time and failed ones get one more try. `VideoFiles::stitch` crops each clip to 1280x720 (or the ratio's size), trims or holds it to its shot's length and lays the song under it. Only shots that need a new clip are rendered; the rest are stitched from their takes. The edit list the file was stitched from is kept as `cut`. A failed render gives credits or plan time back; a new video goes back to its storyboard and a ready one stays ready with its file.
- **Paying.** A first render (every shot needs a clip) costs "Music video credits per minute" (190 by default, about $2.50 a minute of cost) per started minute. A later save pays the same rate by the seconds of the shots it renders (at least 1 credit), and a save that only stitches is free. Plans can give `video_minutes` each month, counted in seconds from the `video_render` jobs that used them and didn't fail; a render uses plan time when enough is left, else credits. `GET /api/creator/videos` returns `minutesLeft`, `secondsLeft` and `ownPhotos` beside the list, and `GET /api/creator/videos/{video}` returns `minutesLeft` and `secondsLeft`. `GET /api/creator/tracks?search=` lists the creator's own tracks to pick from. `GET /api/tracks/{track}/video` gives listeners the owner's newest finished video (`videoUrl`, `posterUrl`, `ratio`), or an empty object; the player shows it muted in place of the artwork, synced to the song. Uploading a photo needs the `video_own_photos` plan feature (off by default) and `consent`.
- **Advanced quality.** `quality: advanced` on `POST /api/creator/tracks/{track}/videos` (default `standard`) needs the `video_advanced` plan feature (off by default). Its renders use "Advanced music video lip sync model" (OmniHuman 1.5 by default, or Kling Avatar 2 or VEED Fabric 1.0) and "Advanced music video b-roll model" (Kling 3.0 by default, or Veo 3.1 Fast or Seedance 2.0, which refuses stills that may show a real person), for "Advanced music video credits per minute" (800 by default, about $10 a minute of cost). Plan video time counts each advanced second as "Advanced music video minute rate" seconds (4 by default), stored on the job as `plan_seconds`. The video returns its `quality`, the list returns `advanced` (whether the plan includes it), and the AI config's `costs` has `videoAdvanced` and `videoAdvancedMinutes`.
- **Shorts.** `POST /api/creator/videos/{video}/shorts` cuts a vertical 720x1280 clip from a ready video for Shorts, Reels and TikTok, free. It takes `start` and `end` (5 to 60 seconds, `end` capped at the video's end) and `focus`, where the full-height frame sits across a wide or square video from 0 (left) to 1 (right, 0.5 by default). `CutShort` cuts it on the queue with `VideoFiles::vertical`, the song fading in and out; the short reports `status` `cutting`, `ready` or `failed`. `GET /api/creator/videos/{video}/shorts` lists them newest first (a video keeps up to 20), `GET .../shorts/{short}` shows one, and `DELETE .../shorts/{short}` removes one. Each returns signed `fileUrl` and `downloadUrl` links. Shorts are kept when the video is saved again.
- **Lyrics.** `lyrics` on `POST /api/creator/tracks/{track}/videos` (`captions` for one line at a time along the bottom, `centered` for one large line in the middle) draws the song's synced lyrics into the video when it's stitched (`LyricCaptions` writes an ASS file, FFmpeg's `ass` filter burns it in with the DejaVu Sans Bold font in `resources/fonts`). `PUT /api/creator/videos/{video}/lyrics` with `lyrics` (a style or `null`) changes it later: a finished video whose shots all have their clips is stitched again for free straight away, otherwise the next save shows them. Both need lyrics with times (`Lyrics::timedLines`). The video returns its `lyrics`.
- **Lyric videos.** `mode: lyrics` makes a lyric video without a storyboard or AI clips: the track's artwork (else its release's or project's, else a plain dark background) sits whole over a blurred fill of itself (`VideoFiles::lyricPoster`), as still shots of about 10 seconds that zoom in and out in turn, with the lyrics on (`captions` unless `lyrics` says otherwise). It renders as soon as it's made and costs nothing. The shots can still be edited like any other video, so a shot given a new prompt renders as b-roll at the usual price.
- **Files.** Portraits, stills, takes, shorts and the video live under `ai/videos/{video}` on the uploads disk, with signed links that work for a day. Deleting a video, its track or its release deletes the folder; `videos:prune-files` deletes folders of videos whose rows are gone some other way. "Longest music video" (360 seconds by default) caps the song length.
- **Choosing models.** `php artisan ai:video-trial <track>` renders one window through each standard candidate to compare them, and `--advanced` through the advanced ones.

## Cloudflare Workers AI

[Workers AI](https://developers.cloudflare.com/ai/models/) is an optional third engine. Replicate stays the default; admins move each tool over on `/admin/ai`.

- **Keys.** `CLOUDFLARE_ACCOUNT_ID` and an API token with the Workers AI permission in `CLOUDFLARE_API_TOKEN`. Partner models (ElevenLabs, MiniMax, Anthropic) are billed through Cloudflare's unified billing, so the account needs credit for them.
- **Music.** "Music model" offers ElevenLabs Music v2 (`elevenlabs/music-v2`, $0.0025 per second, so the default 5 credits per 10 seconds keeps the usual margin) and MiniMax Music 2.6 (`minimax/music-2.6`, $0.15 a song plus $0.01 when it writes the lyrics; 30 credits by default). Both answer with a link to the finished song in the same request.
- **Lyrics.** "Lyrics engine" runs Whisper (`@cf/openai/whisper-large-v3-turbo`, `CLOUDFLARE_LYRICS_MODEL`). Workers AI takes the audio inside the request, so it is first made into a 16 kHz mono MP3.
- **Composer.** "Composer engine" with "Composer writing model on Cloudflare" (`anthropic/claude-haiku-4.5` by default, `CLOUDFLARE_COMPOSER_MODEL`). Any Workers AI text model works: Anthropic models go through the Messages API, the others through the OpenAI-style chat API.
- **Artwork.** "Artwork engine" runs FLUX.1 [schnell] (`@cf/black-forest-labs/flux-1-schnell`, `CLOUDFLARE_ARTWORK_MODEL`), one square image per run, cropped for wide covers.
- **AI moderator.** "AI moderator engine", with `CLOUDFLARE_MODERATOR_MODEL` (`anthropic/claude-haiku-4.5`). Release covers are sent as image links, so the model must read images.
- **Not on Workers AI.** Stem splitting: Workers AI has no source separation model, so stems stay on Demucs or Suno.
- **In code.** `App\Services\Ai\Cloudflare\CloudflareClient` runs models (`ai/run`), and chats with language models. `AiSettings::ENGINES` lists which engines each switchable tool can use.

## Audio quality

- **Stems add up to the song.** Demucs (`htdemucs` weights, set with `REPLICATE_STEMS_VARIANT`) returns WAV. Vocals, drums and bass are kept as separated, and "other" is rebuilt with FFmpeg as the song minus those three, so the four stems played together sound exactly like the song. If the rebuilt part is more than 6 dB louder than Demucs' own "other", the parts didn't line up and Demucs' "other" is kept. Each stem is then encoded once as a 320 kbps MP3 (`App\Services\Audio\StemAudio`).
- **Studio mixes** are rendered on the server with FFmpeg from the saved arrangement and encoded once as a 320 kbps MP3 (see [Studio](./studio#preview-mix)).
- **Uploaded MP3s are kept as they are.** `ProcessAudio` only re-encodes lossless uploads (WAV, FLAC, AIFF, ALAC), since encoding an MP3 again only loses quality.

## Credits

- Each plan gives a number of credits per calendar month. They are used first and reset each month.
- Bought credits come on top and never expire.
- A failed job refunds its credits.
- If a song is made but splitting it into stems fails, the song is added whole and only the split's credits are refunded.

## When a job fails

Failures are logged at `error` level with the exception, so they show with `LOG_LEVEL=error`. The reason is also kept on the job (`ai_jobs.failure`). List recent problems with:

```bash
php artisan ai:jobs --failures
php artisan ai:jobs --status=failed --user=12
```

Admin settings on `/admin/ai`:

| Setting | Default |
| --- | --- |
| Price per credit | By app currency, for example 0.02 USD or 30 NGN |
| Credit packs | `100, 500:10, 2000:20` (pack size, then an optional discount in percent) |
| Music model | `elevenlabs/music` |
| Lyrics, Composer and AI moderator engines | Replicate |
| ElevenLabs Music credits per 10 seconds | 5 |
| MiniMax Music 2.5 credits per song | 30 |
| MiniMax Music 1.5 credits per song | 10 |
| Stable Audio 2.5 credits per track | 40 |
| ElevenLabs Music v2 credits per 10 seconds | 5 |
| MiniMax Music 2.6 credits per song | 30 |
| Stem split credits | 5 |
| Longest generated track | 300 seconds |
| Lyrics credits | 2 |
| Transcribe released tracks | On |
| More explicit words | Empty, added to the built-in list in `config/lyrics.php` |
| More words to review | Empty, added to the built-in list in `config/lyrics.php` |

People buy packs at `/studio/credits` through Paystack, and see their usage there too.

## Lyrics

Lyrics are kept per released track and per project track in the `lyrics` table, as lines with a start and end time in seconds (or none, for lines written before they are synced).

- **Released tracks.** Saving a track with new audio queues `TranscribeTrack`. A track released from the studio takes its project track's lyric sheet. Otherwise, when AI tools and "Transcribe released tracks" are on, Whisper writes the lyrics out from the track's audio (or its project's preview mix). This costs the app about $0.001 a track, and no credits. Lyrics the creator wrote themselves are never replaced. Creators correct lyrics with `PUT /api/creator/tracks/{track}/lyrics`.
- **The studio.** Collaborators edit the lyric sheet of a project track, and can have a stem transcribed for the lyrics credits. Lines are timed to where the stem sits on the track. Saving the sheet updates every track released from it. With `mode: "sync"` (`POST .../stems/{stem}/lyrics`) the sheet keeps its own words and only takes the times: `LyricAligner` matches the written words to the words Whisper heard, in order, and lines nobody sang keep the times they had.
- **Composer songs.** A song made into a project writes its lines to the project track's lyric sheet whenever it is saved, keeping the times of lines that are still there, so released tracks follow the song without losing their sync.
- **The player** reads `GET /api/tracks/{track}/lyrics` and highlights the line being sung.
- **Search.** `GET /api/tracks?search=` matches titles and lyrics (PostgreSQL full text). Each result has `lyricMatch`, the line that matched.
- **Explicit content.** Words from the explicit list mark a released track explicit. Words from the review list send it to the moderation queue as a "Lyrics check" flag, once for each set of words a moderator hasn't already reviewed. Both lists ignore case and match whole words only.

Whisper hears vocals best on their own, so transcribing a vocals stem (for example one made with the stem split) gives cleaner lyrics than a full mix.

## Tempo and key

New tracks and studio mixes are tagged with their BPM and musical key. This runs on the API's own server with FFmpeg, uses no Replicate calls and no credits, and works with AI tools turned off. Admins turn it off with "Detect tempo and key" at `/admin/ai`.

- **When it runs.** Saving a track with new audio, or a project track with a new preview mix, queues `TagAudio`. A track released from the studio takes its project track's tags instead. A project track's tags also pass to its draft releases.
- **How it works.** FFmpeg decodes up to 180 seconds to mono at 11 kHz. Tempo comes from a spectral flux onset curve and its autocorrelation, weighted toward 120 BPM. Key comes from the spectral peaks folded into 12 pitch classes, tuned to the recording, and matched against major and minor key profiles (Albrecht and Shanahan, 2013). A song takes about 2 to 5 seconds. Guesses below 0.2 confidence are left empty.
- **Licensing.** All of it is our own code on published methods, with FFmpeg already in the image. Essentia (AGPL, and its models are CC BY-NC-SA), aubio and libKeyFinder (GPL) were left out.
- **Accuracy.** Like every detector, it sometimes picks half, double or 4/3 of the tempo, or the relative or parallel key. Creators correct tags with `PUT /api/creator/tracks/{track}/tags` or `PUT /api/creator/projects/{project}/tracks/{track}/tags` (`bpm`, `key` like "A minor"). Corrected tags are never replaced. Sending neither detects them again.
- **API.** Tracks and project tracks carry `tags`: `bpm`, `key`, `keyShort` ("Am"), `camelot` ("8A") and `source` (`detected` or `manual`). `GET /api/tracks` filters with `bpm_min`, `bpm_max` and `key` (a full name, short name or Camelot code, comma separated), and `compatible=1` adds the keys that mix with it on the Camelot wheel.
- **Older tracks.** Run `php artisan tags:detect` once to queue every track and mix without tags. `--all` detects again on everything not set by hand.

## Genre and mood

New tracks and studio mixes are tagged with up to three moods, and get a suggested genre: the genre their audio sounds like. The creator's own genre is never changed; the app offers the suggestion when it differs. Listeners see tempo, key and moods only in a song's credits dialog, not on track pages or in lists; the studio shows them to creators.

- **The model.** CLAP (`laion/larger_clap_music_and_speech`, Apache-2.0) scores audio against text, so it can match any label without training. The music-only checkpoint on Hugging Face has a broken text tower (every text embeds the same), so it isn't used. Nobody hosts it on Replicate, so ours lives in `models/style-tagger` (Cog). Push it with the **Push style tagger** GitHub workflow (Actions → Push style tagger → Run), which needs the `REPLICATE_API_TOKEN` secret and creates the model on its first run. It is created public, so Replicate bills only the seconds it runs: a song takes about a second on CPU, well under a tenth of a cent.
- **Turning it on.** At `/admin/ai`, set "Genre and Mood Model" to the pushed model (like `toneflix/style-tagger`). "Detect Genre and Mood" is on by default but does nothing until the model is set and `REPLICATE_API_TOKEN` is in `.env`. The app pays for these calls, not creators.
- **When it runs.** The same moments as tempo and key: new audio on a track, or a new preview mix on a project track, queues `TagStyle`. Tracks released from the studio take their project track's tags, and a project track's tags pass to its draft releases.
- **How it works.** FFmpeg cuts up to 120 seconds from the middle of the song. The model embeds it in 10 second windows, averages them, and scores the average against every genre and every mood, each group adding up to 1. It also sends the average back (512 numbers), which is kept in `style_embeddings`. The genre score blends the text prompts (30%) with the learned genres (70%, once at least two are learned), and the top genre is suggested when it scores at least 0.5. Moods scoring at least 0.15 are kept, strongest first.
- **Learned genres.** `php artisan tags:learn-genres` (Sundays at 05:00) averages the embeddings of released tracks filed under each genre. A genre with at least 8 heard tracks gets a profile in `genre_style_profiles`; every heard song is then scored against the profiles again, without calling the model. The command prints how often a left-out track's own genre came first, from the profiles and from the text prompts, so the gain can be checked on the real catalog.
- **Accuracy.** On 466 labelled GTZAN clips (10 genres), the text prompts alone put the right genre first out of our 54 for 35%. With 8 example tracks per genre learned, the blend was right for 86%; at 0.5 and above it was suggested for 92% of clips and right for 90% of those. With 3 examples it was already 80%. Text prompt misses are mostly neighbours (rock as blues, metal as punk, reggae as reggaeton, jazz as classical). GTZAN has only 10 well separated genres and repeats artists, so close neighbours in our list (afrobeats, afropop, afro-fusion) will score lower; the command's numbers are the ones to trust. The genre stays a "sounds like" suggestion, never set. Moods read well on clear cases (metal as aggressive, ballads as romantic) but have no labelled set to measure against.
- **Genre prompts.** Genres are scored by "This is a {title} song." CLAP knows little about many African and regional genres by name, so these carry a short description instead (Genres page, "What the tagger listens for"; defaults in `database/data/genre-prompts.php`).
- **Lyrics.** With "Read Lyrics for Mood" on, the Composer writing model reads a track's lyrics and names up to three moods. Those count for 30% against the audio's 70%. New lyrics are read again without listening to the audio again.
- **Moods.** happy, sad, energetic, calm, romantic, dark, uplifting, aggressive, dreamy, melancholic, playful, epic, tense, nostalgic, groovy, sensual (`App\Enums\Mood`).
- **Corrections.** `PUT /api/creator/tracks/{track}/moods` or `PUT /api/creator/projects/{project}/tracks/{track}/moods` with `moods` (up to three). Moods set by hand are never replaced. Sending none goes back to the detected ones.
- **API.** Tracks and project tracks carry `styles`: `moods`, `source` (`detected` or `manual`) and `suggestedGenreId`. `GET /api/tracks?mood=happy,calm` returns tracks with any of those moods.
- **Older tracks.** Run `php artisan tags:styles` once after setting the model. `--all` listens again to everything, which is needed once after the model update that sends embeddings back, so older songs can be learned from.
- **Licensing.** The model code and weights are Apache-2.0 (the LAION-CLAP checkpoints are CC0). Essentia's genre and mood models were left out because they are CC BY-NC-SA, which rules out commercial use without a paid licence.

## In code

- `App\Services\Ai\AiStudio` starts, runs and fails jobs (`ai_jobs` table).
- `App\Services\Ai\Credits` spends, refunds and adds credits.
- Each task is an `AiTask` in `App\Services\Ai\Tasks` (`GenerateMusic`, `SplitStems`, `TranscribeLyrics`) and names the `AiEngine` it runs on.
- Stem splitting goes through a `StemSplitter` in `App\Services\Ai\Stems`: `DemucsSplitter` (Replicate) or `SunoSplitter`.
- `App\Services\Ai\Suno\SunoClient` starts Suno tasks, polls them, uploads and downloads files.
- Section edits go through `App\Services\Ai\Tasks\EditSection`, which plans the window with `EditWindow`, runs a `SectionEditor` and splices with `StemAudio::fit()` and `splice()`.
- `App\Services\Lyrics\Lyrics` saves lyrics and applies the explicit and review checks (`LyricsCheck`). `Transcriber` calls Whisper.
- `App\Services\Audio\AudioTagger` saves tempo and key tags. `Analysis\AudioAnalyzer` decodes audio for `TempoDetector` and `KeyDetector`.
- `App\Services\Audio\StyleTagger` saves moods and the suggested genre. `App\Services\Ai\Styles\StyleModel` cuts the excerpt and calls the model. `App\Services\Audio\GenreProfiles` learns genre profiles and scores embeddings against them.
- `laravel/ai` has no Replicate driver, so a custom `replicate` driver is registered in `AppServiceProvider`, and Demucs is called through `ReplicateClient`.
