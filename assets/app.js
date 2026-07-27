/*
 * Main JavaScript entry point, loaded through the importmap() Twig function.
 * Importing the stylesheet here lets AssetMapper emit the matching <link> tag.
 */

import './stimulus_bootstrap.js';
import './styles/app.css';