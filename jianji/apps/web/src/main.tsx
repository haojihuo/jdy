import React from 'react';
import { createRoot } from 'react-dom/client';
import { BrowserRouter, Route, Routes } from 'react-router-dom';
import { BASE, installFontFaces } from './base';
import { Console } from './console/Console';
import { Editor } from './editor/Editor';
import './styles.css';

installFontFaces();

createRoot(document.getElementById('root')!).render(
  <React.StrictMode>
    <BrowserRouter basename={BASE || '/'}>
      <Routes>
        <Route path="/editor/:id" element={<Editor />} />
        <Route path="*" element={<Console />} />
      </Routes>
    </BrowserRouter>
  </React.StrictMode>,
);
