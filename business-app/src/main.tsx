import { StrictMode } from 'react'
import { createRoot } from 'react-dom/client'
import './index.css'
import ConnectionStatus from './ConnectionStatus.tsx'
import App from './App.tsx'

createRoot(document.getElementById('root')!).render(
  <StrictMode>
    <ConnectionStatus><App /></ConnectionStatus>
  </StrictMode>,
)
