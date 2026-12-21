# Motion scene assets (CRM-MOTION-21)

Extracted unchanged from the owner-approved reference `Flight-Atlas-V5.html` (embedded `files` JSON). Brand recolouring
happens at runtime in `public/js/motion-scenes.js`, as in V5; the files themselves are not modified. They are served
from this application only and loaded lazily when their scene is on screen.

| File | Used for | Source page recorded in V5 | SHA-256 |
| --- | --- | --- | --- |
| 404.json | 404 and other 4xx | https://lottiefiles.com/free-animation/looped-404-error-animation-YdIFC4QjMw | f0f5869fc7b834e0e471f5d8c850b371d3f6313dae209855912cf6bc560a9488 |
| 500.json | 500 and other 5xx (technician) | https://lottiefiles.com/free-animation/server-error-vImR1iKuAE | ed160b7d309a57a3c959616f831d75c031ed48fa4704d0917caa7803b37d608e |
| 502.json | 502 (flight over clouds) | https://lottiefiles.com/free-animation/no-place-like-home-flight-43qeb3PEPd | fd2907a0ace26f164a1fa021548917db87238164fd76eb96a3cc1656a4f77ea2 |
| 503.json | 503 | https://lottiefiles.com/free-animation/under-maintenance-xGYDa4DHL3 | 3fcaac6d10d432b5d20651a3424cddb4c733c6b1086664aa6c9cfa7cd36c5e56 |
| offline.json | offline notice | https://lottiefiles.com/free-animation/no-connection-zD7pwxybpR | e5f73cc1f994779c9758a2a9c18ca0746e02b46dabc105c3c0b46705eda9adfa |
| empty.json | empty client directory (staff travel agent with boarding pass) | https://lottiefiles.com/free-animation/customer-service-yw3FCO0uoG | 347088b8e0c7b50d6b8684bc4e341e5c03c96a6d8b894b4f541e5652de3fd08d |
| login.json | login loading | https://lottiefiles.com/free-animation/flight-loader-lottie-json-animation-kEpRO1MBju | 53d60b390c72177ef4865050a5a5e53921de5775a169f31c0547147fbf7eb596 |

Licence: the V5 reference credits each file to LottieFiles under the LottieFiles licence page
(https://lottiefiles.com/page/license, the "Lottie Simple License" for free animations). That licence text was not
re-fetched or verified in this local-only pass; the owner should confirm it for each listed page before release.

Player: `public/ui/lottie/lottie.min.js` is lottie-web 5.12.2 (Bodymovin), MIT licence in `public/ui/lottie/LICENSE`,
SHA-256 e3b48285f51796d554c018362430a88cf24812fc65797a40ae9281287a92d4ef, extracted from the same V5 reference.

The remaining V5 scenes (401, 403, 419, 429, 504, no results, saved) are original vector drawings ported from the V5
source into `motion-scenes.js`; they need no asset file.
