# face-api (vendored)

- **What:** `@vladmandic/face-api` 1.7.15, the browser build (`dist/face-api.js`), with three of its models in `model/`:
  - `ssd_mobilenetv1` finds faces;
  - `face_landmark_68` aligns them;
  - `face_recognition` turns each into 128 numbers.
- **Licences:**
  - face-api is MIT (`LICENSE.txt`).
  - The build bundles TensorFlow.js, which is Apache-2.0 (https://github.com/tensorflow/tfjs/blob/master/LICENSE).
  - The models are MIT, from face-api.
- **Why it is here and not on a CDN:** group photos are read in the member's own browser, and nothing about a face may leave Afrovanguard (ADR 0028). Serving the engine and models from this site keeps that true, and keeps it working under the site's CSP (`script-src 'self'`, `connect-src 'self'`).
- **Used by:** `portal/projects.js`, loaded only when a member adds a photo or turns recognition on.
- **Upgrading:** replace `face-api.js` and the three models together, then run `php tests/run.php workprojects`. Templates made with another model version do not match, so a model change means members enrol again: change `FaceMatch::MODEL` and delete the old templates.
